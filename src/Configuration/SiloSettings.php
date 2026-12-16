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
 * A Silo's settings (contracts Settings; D48, D51; rules configuration.*): definitions and the application
 * layer from boot, the Silo layer and each place's (scope's) layer as append-only histories in the Silo
 * database, versioned per (key, scope).
 *
 * Policy on `setting` (attributes key, owner, and scope for a place): READ, CONFIGURE (audited when
 * allowed). A sensitive setting's change also needs Core's approved change of type `configuration`, bound
 * to the digest of {silo_id, key, value}, plus scope for a place. value() is the application's own read:
 * no Policy, no audit, cached per (Silo, scope). Changes publish SettingChanged.v2, and v1 too for the
 * Silo layer during the migration.
 */
final class SiloSettings implements Settings
{
    private const PRODUCER = 'module-configuration';

    /** Cache entries kept before the cache is dropped whole: one per Silo and per place read. */
    private const CACHE_ENTRIES = 1000;

    /** @var array<string, array{at: int, latest: array<string, array<string, mixed>>}> "silo\0scope" => cache */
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

    public function value(SiloContext $context, string $key, ?string $scope = null): mixed
    {
        $d = $this->definition($key);
        $scope = $this->scope($scope);
        $layers = ['application' => $this->definitions->application($key), 'silo' => $this->cached($context, null)[$key]['value'] ?? null];
        if (SettingRules::appliesTo($d, $scope)) {
            $layers['scope'] = $this->cached($context, $scope)[$key]['value'] ?? null;
        }

        return SettingRules::resolve($d, $layers, $scope)[0];
    }

    public function setting(SiloContext $context, string $key, ?string $scope = null): array
    {
        $d = $this->definition($key);
        $scope = $this->scope($scope);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $d, $scope): array {
            $place = SettingRules::appliesTo($d, $scope) ? $scope : null;
            $this->authorize($context, 'READ', $d['key'], $place);

            return $this->view($context, $d, $this->records->latest($tx, $d['key'], null), $place,
                $place === null ? null : $this->records->latest($tx, $d['key'], $place));
        });
    }

    public function settings(SiloContext $context, ?string $scope = null): array
    {
        $scope = $this->scope($scope);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $scope): array {
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'setting', null, $scope === null ? [] : ['scope' => $scope]));
            $silo = $this->records->allLatest($tx, null);
            $places = $scope === null ? [] : $this->records->allLatest($tx, $scope);

            return array_values(array_map(function (array $d) use ($context, $scope, $silo, $places): array {
                $place = SettingRules::appliesTo($d, $scope) ? $scope : null;

                return $this->view($context, $d, $silo[$d['key']] ?? null, $place, $place === null ? null : ($places[$d['key']] ?? null));
            }, $this->definitions->all()));
        });
    }

    public function versions(SiloContext $context, string $key, ?string $scope = null): array
    {
        $d = $this->definition($key);
        $scope = $this->scope($scope);
        if ($scope !== null && !SettingRules::appliesTo($d, $scope)) {
            throw ContractViolation::validation("Setting {$d['key']} takes no value for {$scope}.");
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $d, $scope): array {
            $this->authorize($context, 'READ', $d['key'], $scope);

            return $this->records->versions($tx, $d['key'], $scope);
        });
    }

    public function overrides(SiloContext $context, string $key): array
    {
        $d = $this->definition($key);
        if (!isset($d['scope_type'])) {
            throw ContractViolation::validation("Setting {$d['key']} takes no values per place.");
        }

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $d): array {
            $this->authorize($context, 'READ', $d['key']);
            $overrides = [];
            foreach ($this->records->overrides($tx, $d['key']) as $v) {
                $overrides[] = ['scope' => $v['scope'], 'value' => $v['value'], 'version' => $v['version'], 'updated_at' => $v['created_at']];
            }
            usort($overrides, static fn (array $a, array $b): int => strcmp($a['scope'], $b['scope']));

            return ['key' => $d['key'], 'silo_id' => $context->siloId->value, 'scope_type' => $d['scope_type'], 'overrides' => $overrides];
        });
    }

    public function set(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        return $this->change($context, 'setSetting', $request, $key, ...$this->setRequest($request));
    }

    public function setIn(WorkTransaction $tx, SiloContext $context, array $request, IdempotencyKey $key): array
    {
        return $this->changeIn($tx, $context, 'setSetting', $request, $key, ...$this->setRequest($request));
    }

    public function clear(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        return $this->change($context, 'clearSetting', $request, $key, ...$this->clearRequest($request));
    }

    public function clearIn(WorkTransaction $tx, SiloContext $context, array $request, IdempotencyKey $key): array
    {
        return $this->changeIn($tx, $context, 'clearSetting', $request, $key, ...$this->clearRequest($request));
    }

    /** @return array{0: array<string, mixed>, 1: callable} the definition and the decision of a set request */
    private function setRequest(array $request): array
    {
        $this->shape($request, ['key', 'value', 'reason'], ['change_id', 'scope']);
        $d = $this->overridable($request['key'], $request['scope'] ?? null);
        try {
            $value = SettingRules::checkValue($d, $request['value']);
        } catch (ContractViolation) {
            throw ContractViolation::validation("That value does not fit setting {$d['key']}.");
        }

        return [$d, static fn (?array $latest): array => ['set', $value, null]];
    }

    /** @return array{0: array<string, mixed>, 1: callable} the definition and the decision of a clear request */
    private function clearRequest(array $request): array
    {
        $this->shape($request, ['key', 'reason'], ['change_id', 'scope']);
        $d = $this->overridable($request['key'], $request['scope'] ?? null);

        return [$d, static function (?array $latest) use ($d, $request): array {
            if ($latest === null || $latest['value'] === null) {
                throw ContractViolation::validation(isset($request['scope'])
                    ? "Setting {$d['key']} has no override for {$request['scope']} to clear."
                    : "Setting {$d['key']} has no Silo override to clear.");
            }

            return ['clear', null, null];
        }];
    }

    public function rollback(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        $this->shape($request, ['key', 'version', 'reason'], ['change_id', 'scope']);
        if (!\is_int($request['version']) || $request['version'] < 1) {
            throw ContractViolation::validation('A version is a positive integer.');
        }
        $d = $this->overridable($request['key'], $request['scope'] ?? null);

        return $this->change($context, 'rollbackSetting', $request, $key, $d, function (?array $latest, WorkTransaction $tx) use ($d, $request): array {
            $target = $this->records->version($tx, $d['key'], $request['scope'] ?? null, $request['version'])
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
     * One change of the Silo layer or of one place, in one unit of work: replay, Policy, the approved change
     * for a sensitive setting, the new version, Audit, the events, the idempotency record.
     *
     * @param callable(?array, WorkTransaction): array{0: string, 1: mixed, 2: ?int} $decide change, value, rolled_back_to
     */
    private function change(SiloContext $context, string $operation, array $request, IdempotencyKey $key, array $d, callable $decide): array
    {
        $result = $this->work->run($context, fn (WorkTransaction $tx): array => $this->changeBody($tx, $context, $operation, $request, $key, $d, $decide));
        $this->dropCache($context);

        return $result;
    }

    /**
     * change(), inside the caller's unit of work (D63). The cache is dropped at once (Q3): a dropped cache costs a
     * fresh read, never a value served before it commits.
     */
    private function changeIn(WorkTransaction $tx, SiloContext $context, string $operation, array $request, IdempotencyKey $key, array $d, callable $decide): array
    {
        $silo = $tx->connection()->query('SELECT silokit_current_silo()')->fetchColumn();
        if ($silo !== $context->siloId->value) {
            throw ContractViolation::validation('The context is not the Silo of this unit of work.');
        }
        $this->dropCache($context);
        $result = $this->changeBody($tx, $context, $operation, $request, $key, $d, $decide);
        $this->dropCache($context);

        return $result;
    }

    private function changeBody(WorkTransaction $tx, SiloContext $context, string $operation, array $request, IdempotencyKey $key, array $d, callable $decide): array
    {
        $requestHash = CanonicalJson::digest(['operation' => $operation, 'request' => $request + ['change_id' => null]]);
        $scope = $request['scope'] ?? null;
        $this->records->lock($tx, 'setting:' . $d['key'] . ($scope === null ? '' : '@' . $scope));
        $prior = $this->records->request($tx, $context->principal->id()->value, $operation, $key->hash());
        if ($prior !== null) {
            if (!hash_equals($prior['request_hash'], $requestHash)) {
                throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
            }

            return $prior['result'];
        }
        $this->authorize($context, 'CONFIGURE', $d['key'], $scope, sensitive: true);
        $latest = $this->records->latest($tx, $d['key'], $scope);
        [$change, $value, $rolledBackTo] = $decide($latest, $tx);
        $changeId = $request['change_id'] ?? null;
        if ($d['sensitive']) {
            $this->requireApproval($context, $d['key'], $scope, $value, $changeId);
        } elseif ($changeId !== null) {
            throw ContractViolation::validation("Setting {$d['key']} is not sensitive: it takes no change_id.");
        }
        $version = ['version_id' => Id::generate(IdType::SettingVersion)->value, 'silo_id' => $context->siloId->value]
            + ($scope === null ? [] : ['scope' => $scope]) + [
            'key' => $d['key'], 'version' => ($latest['version'] ?? 0) + 1, 'change' => $change, 'value' => $value, 'previous_value' => $latest['value'] ?? null,
            'rolled_back_to' => $rolledBackTo, 'reason' => $request['reason'], 'changed_by' => $context->principal->id()->value,
            'change_id' => $changeId, 'created_at' => $this->clock->now()->toString(),
        ];
        $this->records->addVersion($tx, $version);
        $place = $scope === null ? [] : ['scope' => $scope];
        $tx->audit()->record($context, 'CONFIGURE', 'setting', $d['key'], AuditResult::Success, $request['reason'],
            $place + ['value' => $version['previous_value']], $place + ['value' => $value, 'version' => $version['version'], 'change' => $change]);
        $this->publish($context, $tx, $d, $scope, $version['version'], $change);
        $this->records->saveRequest($tx, $context->principal->id()->value, $operation, $key->hash(), $requestHash, $version);

        return $version;
    }

    /** Rule configuration.cache: this process sees its own change at once, at the Silo and every place. */
    private function dropCache(SiloContext $context): void
    {
        foreach (array_keys($this->cache) as $entry) {
            if (str_starts_with($entry, $context->siloId->value . "\0")) {
                unset($this->cache[$entry]);
            }
        }
    }

    /** SettingChanged.v2 for every change; v1 as well for a Silo-layer change while consumers migrate (D51 S4). */
    private function publish(SiloContext $context, WorkTransaction $tx, array $d, ?string $scope, int $version, string $change): void
    {
        $data = ['key' => $d['key'], 'owner' => SettingRules::owner($d['key']), 'layer' => $scope === null ? 'silo' : 'scope'];
        $tail = ['version' => $version, 'change' => $change, 'sensitive' => $d['sensitive']];
        $aggregate = $scope === null ? $d['key'] : $d['key'] . '@' . $scope;
        $event = fn (int $v, array $payload): EventEnvelope => new EventEnvelope(Id::generate(IdType::Event), 'SettingChanged', $v,
            Scope::silo($context->siloId), 'setting', $aggregate, $version, $this->clock->now(), self::PRODUCER, $context->correlationId, null,
            $context->requestId, $payload);
        if ($scope === null) {
            $tx->outbox()->add($event(1, $data + $tail));
        }
        $tx->outbox()->add($event(2, $data + ['scope' => $scope] + $tail));
    }

    /**
     * The latest versions of one layer for value(), cached per (Silo, scope) for at most the staleness.
     *
     * @return array<string, array<string, mixed>>
     */
    private function cached(SiloContext $context, ?string $scope): array
    {
        $now = $this->clock->now()->value->getTimestamp();
        $entry = $context->siloId->value . "\0" . ($scope ?? '');
        if (!isset($this->cache[$entry]) || $this->maxStalenessSeconds === 0 || $now - $this->cache[$entry]['at'] >= $this->maxStalenessSeconds) {
            if (\count($this->cache) >= self::CACHE_ENTRIES) {
                $this->cache = [];
            }
            $this->cache[$entry] = ['at' => $now, 'latest' => $this->work->run($context, fn (WorkTransaction $tx): array => $this->records->allLatest($tx, $scope))];
        }

        return $this->cache[$entry]['latest'];
    }

    private function requireApproval(SiloContext $context, string $key, ?string $scope, mixed $value, mixed $changeId): void
    {
        if (!\is_string($changeId) || preg_match('/^chg_[0-9A-HJKMNP-TV-Z]{26}$/D', $changeId) !== 1) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "Setting {$key} is sensitive: its change needs an approved change.");
        }
        if (!$this->approvedChanges->approved($context, Id::of(IdType::Change, $changeId), 'configuration', SettingRules::changeDigest($context->siloId, $key, $value, $scope))) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "Change {$changeId} does not approve this value of {$key}" . ($scope === null ? '.' : " for {$scope}."));
        }
    }

    /**
     * @param string|null $scope a place of the definition's scope type, or null for the Silo's view
     * @return array<string, mixed> contracts configuration/setting
     */
    private function view(SiloContext $context, array $d, ?array $latest, ?string $scope = null, ?array $placeLatest = null): array
    {
        $application = $this->definitions->application($d['key']);
        $silo = $latest['value'] ?? null;
        $place = $placeLatest['value'] ?? null;
        $layers = [['layer' => 'default', 'value' => $d['default'], 'version' => null, 'updated_at' => null]];
        if ($application !== null) {
            $layers[] = ['layer' => 'application', 'value' => $application, 'version' => null, 'updated_at' => null];
        }
        if ($silo !== null) {
            $layers[] = ['layer' => 'silo', 'value' => $silo, 'version' => $latest['version'], 'updated_at' => $latest['created_at']];
        }
        if ($place !== null) {
            $layers[] = ['layer' => 'scope', 'value' => $place, 'version' => $placeLatest['version'], 'updated_at' => $placeLatest['created_at']];
        }
        [$value, $source] = SettingRules::resolve($d, ['application' => $application, 'silo' => $silo, 'scope' => $place], $scope);

        return ['key' => $d['key'], 'silo_id' => $context->siloId->value] + ($scope === null ? [] : ['scope' => $scope])
            + ['type' => $d['type'], 'description' => $d['description'], 'sensitive' => $d['sensitive'], 'overridable_at' => $d['overridable_at']]
            + (isset($d['scope_type']) ? ['scope_type' => $d['scope_type']] : [])
            + ['layers' => $layers, 'value' => $value, 'source' => $source];
    }

    private function authorize(SiloContext $context, string $action, string $key, ?string $scope = null, bool $sensitive = false): void
    {
        $attributes = ['key' => $key, 'owner' => SettingRules::owner($key)] + ($scope === null ? [] : ['scope' => $scope]);
        $this->authorization->authorize(new PolicyRequest($context, $action, 'setting', $key, $attributes), $sensitive);
    }

    /** A named place, checked (rule configuration.scope); null for the Silo. */
    private function scope(mixed $scope): ?string
    {
        if ($scope === null) {
            return null;
        }
        if (!\is_string($scope)) {
            throw ContractViolation::validation('A scope is <scope_type>:<id>.');
        }
        SettingRules::scopeRef($scope);

        return $scope;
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

    /** The definition a change may touch at the layer it names (rule configuration.history). @return array<string, mixed> */
    private function overridable(mixed $key, mixed $scope): array
    {
        $d = $this->definition($key);
        $scope = $this->scope($scope);
        if ($scope === null && !\in_array('silo', $d['overridable_at'], true)) {
            throw ContractViolation::validation("Setting {$d['key']} cannot be overridden for a Silo.");
        }
        SettingRules::changeLayer($d, $scope);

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
