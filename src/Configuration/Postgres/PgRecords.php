<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Postgres;

use SiloKit\Configuration\Records;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Time\Timestamp;

/**
 * Settings and secrets in the Silo database (Silo migration 0001), through Core's unit of work: row-level
 * security scopes every statement to the context Silo.
 *
 * @internal
 */
final class PgRecords implements Records
{
    private const VERSION = 'version_id, silo_id, key, version, change, value::text AS value, previous_value::text AS previous_value,
        rolled_back_to, reason, changed_by, change_id, created_at';
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function lock(WorkTransaction $tx, string $name): void
    {
        $tx->connection()->prepare("SELECT pg_advisory_xact_lock(hashtextextended('silokit.configuration:' || silokit_current_silo() || ':' || :n, 0))")
            ->execute(['n' => $name]);
    }

    public function latest(WorkTransaction $tx, string $key): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::VERSION . ' FROM configuration_versions WHERE key = :k ORDER BY version DESC LIMIT 1');
        $q->execute(['k' => $key]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::version_($row);
    }

    public function allLatest(WorkTransaction $tx): array
    {
        $rows = $tx->connection()->query('SELECT DISTINCT ON (key) ' . self::VERSION . ' FROM configuration_versions ORDER BY key, version DESC')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[$row['key']] = self::version_($row);
        }

        return $out;
    }

    public function versions(WorkTransaction $tx, string $key): array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::VERSION . ' FROM configuration_versions WHERE key = :k ORDER BY version DESC');
        $q->execute(['k' => $key]);

        return array_map(self::version_(...), $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function version(WorkTransaction $tx, string $key, int $version): ?array
    {
        $q = $tx->connection()->prepare('SELECT ' . self::VERSION . ' FROM configuration_versions WHERE key = :k AND version = :v');
        $q->execute(['k' => $key, 'v' => $version]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::version_($row);
    }

    public function addVersion(WorkTransaction $tx, array $v): void
    {
        $tx->connection()->prepare('INSERT INTO configuration_versions (version_id, key, version, change, value, previous_value, rolled_back_to,
                reason, changed_by, change_id, created_at)
            VALUES (:id, :key, :version, :change, :value::jsonb, :previous::jsonb, :rolled, :reason, :by, :change_id, :at)')->execute([
            'id' => $v['version_id'], 'key' => $v['key'], 'version' => $v['version'], 'change' => $v['change'],
            'value' => $v['value'] === null ? null : json_encode($v['value'], self::JSON),
            'previous' => $v['previous_value'] === null ? null : json_encode($v['previous_value'], self::JSON),
            'rolled' => $v['rolled_back_to'], 'reason' => $v['reason'], 'by' => $v['changed_by'], 'change_id' => $v['change_id'], 'at' => $v['created_at'],
        ]);
    }

    public function secret(WorkTransaction $tx, string $ref): ?array
    {
        $q = $tx->connection()->prepare('SELECT ref, key_id, sealed, fingerprint, set_by, set_at FROM configuration_secrets WHERE ref = :r');
        $q->execute(['r' => $ref]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $sealed = \is_resource($row['sealed']) ? stream_get_contents($row['sealed']) : $row['sealed'];

        return ['ref' => $row['ref'], 'key_id' => $row['key_id'], 'sealed' => (string) $sealed, 'fingerprint' => $row['fingerprint'],
            'set_by' => $row['set_by'], 'set_at' => Timestamp::fromDateTime(new \DateTimeImmutable($row['set_at']))->toString()];
    }

    public function saveSecret(WorkTransaction $tx, array $s): void
    {
        $q = $tx->connection()->prepare('INSERT INTO configuration_secrets (ref, key_id, sealed, fingerprint, set_by, set_at)
            VALUES (:ref, :key_id, :sealed, :fp, :by, :at)
            ON CONFLICT (silo_id, ref) DO UPDATE SET key_id = EXCLUDED.key_id, sealed = EXCLUDED.sealed, fingerprint = EXCLUDED.fingerprint,
                set_by = EXCLUDED.set_by, set_at = EXCLUDED.set_at');
        foreach (['ref' => $s['ref'], 'key_id' => $s['key_id'], 'fp' => $s['fingerprint'], 'by' => $s['set_by'], 'at' => $s['set_at']] as $k => $v) {
            $q->bindValue($k, $v);
        }
        $q->bindValue('sealed', $s['sealed'], \PDO::PARAM_LOB);
        $q->execute();
    }

    public function deleteSecret(WorkTransaction $tx, string $ref): void
    {
        $tx->connection()->prepare('DELETE FROM configuration_secrets WHERE ref = :r')->execute(['r' => $ref]);
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        $q = $tx->connection()->prepare('SELECT request_hash, result::text AS result FROM configuration_requests
            WHERE principal_id = :p AND operation = :o AND key_hash = :k');
        $q->execute(['p' => $principalId, 'o' => $operation, 'k' => $keyHash]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['request_hash' => $row['request_hash'], 'result' => json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR)];
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $tx->connection()->prepare('INSERT INTO configuration_requests (principal_id, operation, key_hash, request_hash, result)
            VALUES (:p, :o, :k, :r, :result::jsonb)')->execute([
            'p' => $principalId, 'o' => $operation, 'k' => $keyHash, 'r' => $requestHash, 'result' => json_encode($result, self::JSON),
        ]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> contracts configuration/version */
    private static function version_(array $r): array
    {
        $json = static fn (?string $v): mixed => $v === null ? null : json_decode($v, true, flags: JSON_THROW_ON_ERROR);

        return [
            'version_id' => $r['version_id'], 'silo_id' => $r['silo_id'], 'key' => $r['key'], 'version' => (int) $r['version'], 'change' => $r['change'],
            'value' => $json($r['value']), 'previous_value' => $json($r['previous_value']),
            'rolled_back_to' => $r['rolled_back_to'] === null ? null : (int) $r['rolled_back_to'], 'reason' => $r['reason'],
            'changed_by' => $r['changed_by'], 'change_id' => $r['change_id'],
            'created_at' => Timestamp::fromDateTime(new \DateTimeImmutable($r['created_at']))->toString(),
        ];
    }
}
