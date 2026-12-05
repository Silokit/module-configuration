<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Contracts\Database\WorkTransaction;

/**
 * The module's rows, inside a Core unit of work. Postgres\PgRecords is the implementation; Silo migration
 * 0001 enforces the history rules again (append-only, versions without gaps). A version is a contracts
 * configuration/version document; a secret row is {ref, key_id, sealed (binary), fingerprint, set_by, set_at}.
 *
 * @internal
 */
interface Records
{
    public function lock(WorkTransaction $tx, string $name): void;

    /** @return array<string, mixed>|null the key's latest version */
    public function latest(WorkTransaction $tx, string $key): ?array;

    /** @return array<string, array<string, mixed>> key => latest version, for every key with one */
    public function allLatest(WorkTransaction $tx): array;

    /** @return list<array<string, mixed>> newest first */
    public function versions(WorkTransaction $tx, string $key): array;

    /** @return array<string, mixed>|null */
    public function version(WorkTransaction $tx, string $key, int $version): ?array;

    /** @param array<string, mixed> $version */
    public function addVersion(WorkTransaction $tx, array $version): void;

    /** @return array<string, mixed>|null */
    public function secret(WorkTransaction $tx, string $ref): ?array;

    /** Inserts or replaces (the old sealed value is overwritten). @param array<string, mixed> $secret */
    public function saveSecret(WorkTransaction $tx, array $secret): void;

    public function deleteSecret(WorkTransaction $tx, string $ref): void;

    /** @return array{request_hash: string, result: array<string, mixed>}|null */
    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array;

    /** @param array<string, mixed> $result */
    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void;
}
