<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Change\ApprovedChanges;
use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\EventEnvelope;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Idempotency\Scope;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Time\Clock;

/**
 * A Silo's settings (contracts Settings; D48; rules configuration.*): definitions and the application
 * layer from boot, the Silo layer as an append-only history in the Silo database.
 *
 * Policy on `setting` (attributes key, owner): READ, CONFIGURE (audited when allowed). A sensitive
 * setting's change also needs Core's approved change of type `configuration`, bound to the digest of
 * {silo_id, key, value}. value() is the application's own read: no Policy, no audit, cached.
 */
final class SiloSettings implements Settings
{
    private const PRODUCER = 'module-configuration';

    /** @var array<string, array{at: int, latest: array<string, array<string, mixed>>}> silo => cache */
    private array $cache = [];

    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly ApprovedChanges $approvedChanges,
        private readonly Clock $clock,
        private readonly Records $records,
        private readonly Definitions $definitions,
        private readonly int $maxStalenessSeconds = SettingRules::DEFAULT_MAX_STALENESS_SECONDS,
    ) {
        if ($maxStalenessSeconds < 0 || $maxStalenessSeconds > 3600) {
            throw new \InvalidArgumentException('max_staleness_seconds is 0–3600.');
        }
    }

    public function value(SiloContext $context, string $key): mixed
    {
        $d = $this->definition($key);
        $now = $this->clock->now()->value->getTimestamp();
        $silo = $context->siloId->value;
        if (!isset($this->cache[$silo]) || $this->maxStalenessSeconds === 0 || $now - $this->cache[$silo]['at'] >= $this->maxStalenessSeconds) {
            $this->cache[$silo] = ['at' => $now, 'latest' => $this->work->run($context, fn (WorkTransaction $tx): array => $this->records->allLatest($tx))];
        }

        return SettingRules::resolve($d, ['application' => $this->definitions->application($key), 'silo' => $this->cache[$silo]['latest'][$key]['value'] ?? null])[0];
    }

    public function setting(SiloContext $context, string $key): array
    {
        $d = $this->definition($key);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $d): array {
            $this->authorize($context, 'READ', $d['key']);

            return $this->view($context, $d, $this->records->latest($tx, $d['key']));
        });
    }

    public function settings(SiloContext $context): array
    {
        return $this->work->run($context, function (WorkTransaction $tx) use ($context): array {
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'setting', null));
            $latest = $this->records->allLatest($tx);

            return array_values(array_map(fn (array $d): array => $this->view($context, $d, $latest[$d['key']] ?? null), $this->definitions->all()));
        });
    }

    public function versions(SiloContext $context, string $key): array
    {
        $d = $this->definition($key);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $d): array {
            $this->authorize($context, 'READ', $d['key']);

            return $this->records->versions($tx, $d['key']);
        });
    }

    public function set(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        $this->shape($request, ['key', 'value', 'reason'], ['change_id']);
        $d = $this->overridable($request['key']);
        try {
            $value = SettingRules::checkValue($d, $request['value']);
        } catch (ContractViolation) {
            throw ContractViolation::validation("That value does not fit setting {$d['key']}.");
        }

        return $this->change($context, 'setSetting', $request, $key, $d, fn (?array $latest): array => ['set', $value, null]);
    }

    public function clear(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        $this->shape($request, ['key', 'reason'], ['change_id']);
        $d = $this->overridable($request['key']);

        return $this->change($context, 'clearSetting', $request, $key, $d, function (?array $latest) use ($d): array {
            if ($latest === null || $latest['value'] === null) {
                throw ContractViolation::validation("Setting {$d['key']} has no Silo override to clear.");
            }

            return ['clear', null, null];
        });
    }

    public function rollback(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        $this->shape($request, ['key', 'version', 'reason'], ['change_id']);
        if (!\is_int($request['version']) || $request['version'] < 1) {
            throw ContractViolation::validation('A version is a positive integer.');
        }
        $d = $this->overridable($request['key']);

        return $this->change($context, 'rollbackSetting', $request, $key, $d, function (?array $latest, WorkTransaction $tx) use ($d, $request): array {
            $target = $this->records->version($tx, $d['key'], $request['version'])
                ?? throw new SiloKitException(ErrorCode::ResourceNotFound, "Setting {$d['key']} has no version {$request['version']}.");
            if ($target['version'] === $latest['version']) {
                throw ContractViolation::validation('That is already the current version.');
            }
            if ($target['value'] !== null) {
                try {
                    SettingRules::checkValue($d, $target['value']);
                } catch (ContractViolation) {
                    throw ContractViolation::validation("Version {$target['version']} no longer fits setting {$d['key']}.");
                }
            }

            return ['rollback', $target['value'], $target['version']];
        });
    }

    /**
     * One change of the Silo layer, in one unit of work: replay, Policy, the approved change for a sensitive
     * setting, the new version, Audit, the event, the idempotency record.
     *
     * @param callable(?array, WorkTransaction): array{0: string, 1: mixed, 2: ?int} $decide change, value, rolled_back_to
     */
    private function change(SiloContext $context, string $operation, array $request, IdempotencyKey $key, array $d, callable $decide): array
    {
        $requestHash = CanonicalJson::digest(['operation' => $operation, 'request' => $request + ['change_id' => null]]);
        $result = $this->work->run($context, function (WorkTransaction $tx) use ($context, $operation, $request, $key, $d, $decide, $requestHash): array {
            $this->records->lock($tx, 'setting:' . $d['key']);
            $prior = $this->records->request($tx, $context->principal->id()->value, $operation, $key->hash());
            if ($prior !== null) {
                if (!hash_equals($prior['request_hash'], $requestHash)) {
                    throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
                }

                return $prior['result'];
            }
            $this->authorize($context, 'CONFIGURE', $d['key'], sensitive: true);
            $latest = $this->records->latest($tx, $d['key']);
            [$change, $value, $rolledBackTo] = $decide($latest, $tx);
            $changeId = $request['change_id'] ?? null;
            if ($d['sensitive']) {
                $this->requireApproval($context, $d['key'], $value, $changeId);
            } elseif ($changeId !== null) {
                throw ContractViolation::validation("Setting {$d['key']} is not sensitive: it takes no change_id.");
            }
            $version = [
                'version_id' => Id::generate(IdType::SettingVersion)->value, 'silo_id' => $context->siloId->value, 'key' => $d['key'],
                'version' => ($latest['version'] ?? 0) + 1, 'change' => $change, 'value' => $value, 'previous_value' => $latest['value'] ?? null,
                'rolled_back_to' => $rolledBackTo, 'reason' => $request['reason'], 'changed_by' => $context->principal->id()->value,
                'change_id' => $changeId, 'created_at' => $this->clock->now()->toString(),
            ];
            $this->records->addVersion($tx, $version);
            $tx->audit()->record($context, 'CONFIGURE', 'setting', $d['key'], AuditResult::Success, $request['reason'],
                ['value' => $version['previous_value']], ['value' => $value, 'version' => $version['version'], 'change' => $change]);
            $tx->outbox()->add(new EventEnvelope(Id::generate(IdType::Event), 'SettingChanged', 1, Scope::silo($context->siloId), 'setting', $d['key'],
                $version['version'], $this->clock->now(), self::PRODUCER, $context->correlationId, null, $context->requestId,
                ['key' => $d['key'], 'owner' => SettingRules::owner($d['key']), 'layer' => 'silo', 'version' => $version['version'],
                    'change' => $change, 'sensitive' => $d['sensitive']]));
            $this->records->saveRequest($tx, $context->principal->id()->value, $operation, $key->hash(), $requestHash, $version);

            return $version;
        });
        unset($this->cache[$context->siloId->value]); // rule configuration.cache: this process sees its own change at once

        return $result;
    }

    private function requireApproval(SiloContext $context, string $key, mixed $value, mixed $changeId): void
    {
        if (!\is_string($changeId) || preg_match('/^chg_[0-9A-HJKMNP-TV-Z]{26}$/D', $changeId) !== 1) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "Setting {$key} is sensitive: its change needs an approved change.");
        }
        if (!$this->approvedChanges->approved($context, Id::of(IdType::Change, $changeId), 'configuration', SettingRules::changeDigest($context->siloId, $key, $value))) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "Change {$changeId} does not approve this value of {$key}.");
        }
    }

    /** @return array<string, mixed> contracts configuration/setting */
    private function view(SiloContext $context, array $d, ?array $latest): array
    {
        $application = $this->definitions->application($d['key']);
        $silo = $latest['value'] ?? null;
        $layers = [['layer' => 'default', 'value' => $d['default'], 'version' => null, 'updated_at' => null]];
        if ($application !== null) {
            $layers[] = ['layer' => 'application', 'value' => $application, 'version' => null, 'updated_at' => null];
        }
        if ($silo !== null) {
            $layers[] = ['layer' => 'silo', 'value' => $silo, 'version' => $latest['version'], 'updated_at' => $latest['created_at']];
        }
        [$value, $source] = SettingRules::resolve($d, ['application' => $application, 'silo' => $silo]);

        return ['key' => $d['key'], 'silo_id' => $context->siloId->value, 'type' => $d['type'], 'description' => $d['description'],
            'sensitive' => $d['sensitive'], 'overridable_at' => $d['overridable_at'], 'layers' => $layers, 'value' => $value, 'source' => $source];
    }

    private function authorize(SiloContext $context, string $action, string $key, bool $sensitive = false): void
    {
        $this->authorization->authorize(new PolicyRequest($context, $action, 'setting', $key, ['key' => $key, 'owner' => SettingRules::owner($key)]), $sensitive);
    }

    /** @return array<string, mixed> */
    private function definition(mixed $key): array
    {
        if (!\is_string($key)) {
            throw ContractViolation::validation('A setting key is a string.');
        }
        SettingRules::owner($key);

        return $this->definitions->get($key) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, "No setting {$key} is defined.");
    }

    /** @return array<string, mixed> */
    private function overridable(mixed $key): array
    {
        $d = $this->definition($key);
        if (!\in_array('silo', $d['overridable_at'], true)) {
            throw ContractViolation::validation("Setting {$d['key']} cannot be overridden for a Silo.");
        }

        return $d;
    }

    /** @param list<string> $required @param list<string> $optional */
    private function shape(array $request, array $required, array $optional): void
    {
        if (array_diff($required, array_keys($request)) !== [] || array_diff(array_keys($request), [...$required, ...$optional]) !== []) {
            throw ContractViolation::validation('The request is {' . implode(', ', [...$required, ...array_map(static fn ($o) => $o . '?', $optional)]) . '}.');
        }
        if (!\is_string($request['reason'] ?? null) || trim($request['reason']) === '' || mb_strlen($request['reason']) > 500) {
            throw ContractViolation::validation('A change has a reason of 1–500 characters.');
        }
        if (\array_key_exists('change_id', $request) && $request['change_id'] !== null && !\is_string($request['change_id'])) {
            throw ContractViolation::validation('change_id is a change id or null.');
        }
    }
}
