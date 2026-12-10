<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Doubles;

use SiloKit\Configuration\Records;
use SiloKit\Contracts\Database\WorkTransaction;

/**
 * Records in memory, for unit tests only, keyed by Silo like row-level security would scope them, then by
 * key and layer ("key" for the Silo, "key@scope" for a place). It refuses what Silo migrations 0001 and
 * 0002 refuse (a version out of sequence per key and scope), so the service cannot rely on the database alone.
 */
final class InMemorySettingRecords implements Records
{
    /** @var array<string, array<string, list<array<string, mixed>>>> silo => key[@scope] => versions, oldest first */
    public array $versions = [];
    /** @var array<string, array<string, array<string, mixed>>> silo => ref => secret row */
    public array $secrets = [];
    /** @var array<string, array{request_hash: string, result: array<string, mixed>}> */
    public array $requests = [];
    public string $silo = '';

    public function snapshot(): array
    {
        return [$this->versions, $this->secrets, $this->requests];
    }

    public function restore(array $s): void
    {
        [$this->versions, $this->secrets, $this->requests] = $s;
    }

    public function lock(WorkTransaction $tx, string $name): void
    {
    }

    private static function slot(string $key, ?string $scope): string
    {
        return $scope === null ? $key : $key . '@' . $scope;
    }

    public function latest(WorkTransaction $tx, string $key, ?string $scope): ?array
    {
        $v = $this->versions[$this->silo][self::slot($key, $scope)] ?? [];

        return $v === [] ? null : end($v);
    }

    public function allLatest(WorkTransaction $tx, ?string $scope): array
    {
        $out = [];
        foreach ($this->versions[$this->silo] ?? [] as $versions) {
            $last = end($versions);
            if (($last['scope'] ?? null) === $scope) {
                $out[$last['key']] = $last;
            }
        }

        return $out;
    }

    public function versions(WorkTransaction $tx, string $key, ?string $scope): array
    {
        return array_reverse($this->versions[$this->silo][self::slot($key, $scope)] ?? []);
    }

    public function overrides(WorkTransaction $tx, string $key): array
    {
        $out = [];
        foreach ($this->versions[$this->silo] ?? [] as $versions) {
            $last = end($versions);
            if ($last['key'] === $key && isset($last['scope']) && $last['value'] !== null) {
                $out[] = $last;
            }
        }

        return $out;
    }

    public function version(WorkTransaction $tx, string $key, ?string $scope, int $version): ?array
    {
        foreach ($this->versions[$this->silo][self::slot($key, $scope)] ?? [] as $v) {
            if ($v['version'] === $version) {
                return $v;
            }
        }

        return null;
    }

    public function addVersion(WorkTransaction $tx, array $version): void
    {
        $slot = self::slot($version['key'], $version['scope'] ?? null);
        $expected = \count($this->versions[$this->silo][$slot] ?? []) + 1;
        if ($version['version'] !== $expected || $version['silo_id'] !== $this->silo) {
            throw new \LogicException("version {$version['version']} out of sequence (expected {$expected})");
        }
        $this->versions[$this->silo][$slot][] = $version;
    }

    public function secret(WorkTransaction $tx, string $ref): ?array
    {
        return $this->secrets[$this->silo][$ref] ?? null;
    }

    public function saveSecret(WorkTransaction $tx, array $secret): void
    {
        $this->secrets[$this->silo][$secret['ref']] = $secret;
    }

    public function deleteSecret(WorkTransaction $tx, string $ref): void
    {
        unset($this->secrets[$this->silo][$ref]);
    }

    public function request(WorkTransaction $tx, string $principalId, string $operation, string $keyHash): ?array
    {
        return $this->requests["{$this->silo}|{$principalId}|{$operation}|{$keyHash}"] ?? null;
    }

    public function saveRequest(WorkTransaction $tx, string $principalId, string $operation, string $keyHash, string $requestHash, array $result): void
    {
        $this->requests["{$this->silo}|{$principalId}|{$operation}|{$keyHash}"] = ['request_hash' => $requestHash, 'result' => $result];
    }
}
