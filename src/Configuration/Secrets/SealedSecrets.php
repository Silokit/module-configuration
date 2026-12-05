<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Secrets;

use SiloKit\Configuration\Records;
use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Configuration\SecretStore;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Contracts\Secrets\SecretRules;
use SiloKit\Contracts\Time\Clock;

/**
 * The sealed store (D48 G3; rule configuration.secrets): secrets an operator sets for a Silo, each sealed
 * with XChaCha20-Poly1305 under a per-Silo key derived from a master key held outside the database, bound
 * to its reference, Silo and key id. Write-only through the API (status shows a fingerprint); module code
 * reads through ScopedSecrets. Master keys are listed by id: the current one seals, earlier ones still
 * open what they sealed.
 */
final class SealedSecrets implements SecretStore, SecretSource
{
    private const MAX_VALUE = 65536;

    /** @param array<string, string> $masters key id => master key (at least 32 bytes) */
    public function __construct(
        private readonly SiloWork $work,
        private readonly Authorization $authorization,
        private readonly Clock $clock,
        private readonly Records $records,
        #[\SensitiveParameter] private readonly array $masters,
        private readonly string $currentKeyId,
    ) {
        if (!isset($masters[$currentKeyId])) {
            throw new \InvalidArgumentException('The current master key is not among the master keys.');
        }
        foreach ($masters as $id => $master) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', (string) $id) !== 1 || !\is_string($master) || \strlen($master) < 32) {
                throw new \InvalidArgumentException('A master key id is 1–32 lowercase characters and its key at least 32 bytes.');
            }
        }
    }

    public function name(): string
    {
        return 'sealed';
    }

    public function status(SiloContext $context, string $ref): array
    {
        self::ref($ref);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $ref): array {
            $this->authorization->authorize(new PolicyRequest($context, 'READ', 'secret', $ref, ['ref' => $ref]));

            return self::statusOf($context, $ref, $this->records->secret($tx, $ref));
        });
    }

    public function set(SiloContext $context, #[\SensitiveParameter] array $request, IdempotencyKey $key): array
    {
        if (array_diff(['ref', 'value', 'reason'], array_keys($request)) !== [] || \count($request) !== 3) {
            throw ContractViolation::validation('A secret request is {ref, value, reason}.');
        }
        $ref = self::ref($request['ref']);
        $value = $request['value'];
        if (!\is_string($value) || $value === '' || \strlen($value) > self::MAX_VALUE) {
            throw ContractViolation::validation('A secret is 1–65536 bytes of text.');
        }
        $reason = self::reason($request['reason']);
        // Keyed, so the stored hash says nothing about the value.
        $requestHash = 'sha256:' . hash_hmac('sha256', CanonicalJson::encode(['reason' => $reason, 'ref' => $ref, 'value' => $value]),
            hash_hkdf('sha256', $this->masters[$this->currentKeyId], 32, 'silokit.configuration.request.v1:' . $context->siloId->value));

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $ref, $value, $reason, $key, $requestHash): array {
            $this->records->lock($tx, 'secret:' . $ref);
            if (($replay = $this->replay($tx, $context, 'setSecret', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'secret', $ref, ['ref' => $ref]), sensitive: true);
            $before = $this->records->secret($tx, $ref);
            $row = ['ref' => $ref, 'key_id' => $this->currentKeyId, 'sealed' => $this->seal($context, $ref, $value),
                'fingerprint' => SecretRules::fingerprint($this->masters[$this->currentKeyId], $context->siloId, $value),
                'set_by' => $context->principal->id()->value, 'set_at' => $this->clock->now()->toString()];
            $this->records->saveSecret($tx, $row);
            $tx->audit()->record($context, 'CONFIGURE', 'secret', $ref, AuditResult::Success, $reason,
                ['set' => $before !== null, 'fingerprint' => $before['fingerprint'] ?? null], ['set' => true, 'fingerprint' => $row['fingerprint']]);
            $status = self::statusOf($context, $ref, $row);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'setSecret', $key->hash(), $requestHash, $status);

            return $status;
        });
    }

    public function clear(SiloContext $context, array $request, IdempotencyKey $key): array
    {
        if (array_diff(['ref', 'reason'], array_keys($request)) !== [] || \count($request) !== 2) {
            throw ContractViolation::validation('A request to remove a secret is {ref, reason}.');
        }
        $ref = self::ref($request['ref']);
        $reason = self::reason($request['reason']);
        $requestHash = CanonicalJson::digest(['reason' => $reason, 'ref' => $ref]);

        return $this->work->run($context, function (WorkTransaction $tx) use ($context, $ref, $reason, $key, $requestHash): array {
            $this->records->lock($tx, 'secret:' . $ref);
            if (($replay = $this->replay($tx, $context, 'clearSecret', $key, $requestHash)) !== null) {
                return $replay;
            }
            $this->authorization->authorize(new PolicyRequest($context, 'CONFIGURE', 'secret', $ref, ['ref' => $ref]), sensitive: true);
            $before = $this->records->secret($tx, $ref) ?? throw new SiloKitException(ErrorCode::ResourceNotFound, "No secret {$ref} is stored for this Silo.");
            $this->records->deleteSecret($tx, $ref);
            $tx->audit()->record($context, 'CONFIGURE', 'secret', $ref, AuditResult::Success, $reason,
                ['set' => true, 'fingerprint' => $before['fingerprint']], ['set' => false, 'fingerprint' => null]);
            $status = self::statusOf($context, $ref, null);
            $this->records->saveRequest($tx, $context->principal->id()->value, 'clearSecret', $key->hash(), $requestHash, $status);

            return $status;
        });
    }

    public function find(string $ref, ?SiloContext $context): ?string
    {
        if ($context === null) {
            return null; // the sealed store is per Silo
        }
        $row = $this->work->run($context, fn (WorkTransaction $tx): ?array => $this->records->secret($tx, $ref));

        return $row === null ? null : $this->open($context, $ref, $row);
    }

    private function seal(SiloContext $context, string $ref, #[\SensitiveParameter] string $value): string
    {
        $key = SecretRules::sealKey($this->masters[$this->currentKeyId], $context->siloId);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        try {
            return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, SecretRules::associatedData($ref, $context->siloId, $this->currentKeyId), $nonce, $key);
        } finally {
            sodium_memzero($key);
        }
    }

    /** null when the master key is gone or the row was tampered with. */
    private function open(SiloContext $context, string $ref, array $row): ?string
    {
        $master = $this->masters[$row['key_id']] ?? null;
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($master === null || \strlen($row['sealed']) <= $n) {
            return null;
        }
        $key = SecretRules::sealKey($master, $context->siloId);
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($row['sealed'], $n),
                SecretRules::associatedData($ref, $context->siloId, $row['key_id']), substr($row['sealed'], 0, $n), $key);
        } catch (\SodiumException) {
            $plain = false;
        } finally {
            sodium_memzero($key);
        }

        return $plain === false ? null : $plain;
    }

    /** @return array<string, mixed>|null */
    private function replay(WorkTransaction $tx, SiloContext $context, string $operation, IdempotencyKey $key, string $requestHash): ?array
    {
        $prior = $this->records->request($tx, $context->principal->id()->value, $operation, $key->hash());
        if ($prior === null) {
            return null;
        }
        if (!hash_equals($prior['request_hash'], $requestHash)) {
            throw new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.');
        }

        return $prior['result'];
    }

    /** @return array<string, mixed> contracts configuration/secret-status */
    private static function statusOf(SiloContext $context, string $ref, ?array $row): array
    {
        return ['ref' => $ref, 'silo_id' => $context->siloId->value, 'set' => $row !== null, 'fingerprint' => $row['fingerprint'] ?? null,
            'set_by' => $row['set_by'] ?? null, 'set_at' => $row['set_at'] ?? null];
    }

    private static function ref(mixed $ref): string
    {
        if (!\is_string($ref) || \strlen($ref) > 300 || !SecretRules::isRef($ref)) {
            throw ContractViolation::validation('A secret is named by a vault:// reference.');
        }

        return $ref;
    }

    private static function reason(mixed $reason): string
    {
        if (!\is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw ContractViolation::validation('A change has a reason of 1–500 characters.');
        }

        return $reason;
    }
}
