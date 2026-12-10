<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Contracts\Database\WorkTransaction;

/**
 * The module's rows, inside a Core unit of work. Postgres\PgRecords is the implementation; Silo migrations
 * 0001 and 0002 enforce the history rules again (append-only, versions without gaps per key and scope).
 * $scope null is the Silo layer; otherwise one place's layer (D51). A version is a contracts
 * configuration/version document; a secret row is {ref, key_id, sealed (binary), fingerprint, set_by, set_at}.
 *
 * @internal
 */
interface Records
{
    public function lock(WorkTransaction $tx, string $name): void;

    /** @return array<string, mixed>|null the latest version of the key in that layer */
    public function latest(WorkTransaction $tx, string $key, ?string $scope): ?array;

    /** @return array<string, array<string, mixed>> key => latest version in that layer, for every key with one */
    public function allLatest(WorkTransaction $tx, ?string $scope): array;

    /** @return list<array<string, mixed>> newest first */
    public function versions(WorkTransaction $tx, string $key, ?string $scope): array;

    /** @return array<string, mixed>|null */
    public function version(WorkTransaction $tx, string $key, ?string $scope, int $version): ?array;

    /** @return list<array<string, mixed>> the latest version of every place whose value for the key is set (not cleared) */
    public function overrides(WorkTransaction $tx, string $key): array;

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
