<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Configuration\Postgres\PgRecords;
use SiloKit\Configuration\Secrets\EnvironmentSecrets;
use SiloKit\Configuration\Secrets\KeyDirectorySecrets;
use SiloKit\Configuration\Secrets\ScopedSecrets;
use SiloKit\Configuration\Secrets\SealedSecrets;
use SiloKit\Configuration\Secrets\SecretSource;
use SiloKit\Contracts\Configuration\SecretStore;
use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;
use SiloKit\Contracts\Secrets\Secrets;

/**
 * Settings and secrets as an application gets them (D48): `$kit->extension('configuration')`, booted by
 * Core. `->settings` and `->secretStore` share Core's units of work, Policy and Audit; `->secretsFor()`
 * gives a module its scoped Secrets.
 *
 * Configuration (the `configuration` section):
 *   definitions: contracts configuration/definition documents (the application's and its modules');
 *   values: key => value, the application layer (from the deployment's environment);
 *   max_staleness_seconds: 0–3600 (default 30);
 *   secret_sources: order to look in, from sealed, environment, key_directory (default all three);
 *   environment_secrets: vault reference => environment variable; key_directory: a directory path;
 *   master_key_id: the key id that seals new secrets;
 * and at runtime, from the environment, never silokit.yaml: secrets.master: {key_id: key ≥32 bytes, …}.
 */
final class ConfigurationModule implements Provider, Extension
{
    /** @param list<SecretSource> $sources */
    private function __construct(
        public readonly Settings $settings,
        public readonly SecretStore $secretStore,
        private readonly array $sources,
    ) {
    }

    public static function name(): string
    {
        return 'configuration';
    }

    public static function after(): array
    {
        return ['security'];
    }

    public static function boot(Services $services): Extension
    {
        $config = $services->config();
        $masters = $config['secrets']['master'] ?? null;
        $keyId = $config['master_key_id'] ?? null;
        if (!\is_array($masters) || !\is_string($keyId)) {
            throw ContractViolation::validation('configuration needs master_key_id and secrets.master (from the environment).');
        }
        $staleness = $config['max_staleness_seconds'] ?? SettingRules::DEFAULT_MAX_STALENESS_SECONDS;
        try {
            $records = new PgRecords();
            $definitions = new Definitions(self::list($config['definitions'] ?? []), self::map($config['values'] ?? []));
            $sealed = new SealedSecrets($services->work(), $services->authorization(), $services->clock(), $records, $masters, $keyId);
            $settings = new SiloSettings($services->work(), $services->authorization(), $services->approvedChanges(), $services->clock(), $records,
                $definitions, \is_int($staleness) ? $staleness : -1);
            $sources = [];
            foreach ($config['secret_sources'] ?? ['sealed', 'environment', 'key_directory'] as $source) {
                $sources[] = match ($source) {
                    'sealed' => $sealed,
                    'environment' => new EnvironmentSecrets(self::map($config['environment_secrets'] ?? [])),
                    'key_directory' => isset($config['key_directory']) ? new KeyDirectorySecrets((string) $config['key_directory']) : null,
                    default => throw new \InvalidArgumentException("Unknown secret source {$source}."),
                };
            }
        } catch (\InvalidArgumentException $e) {
            throw ContractViolation::validation($e->getMessage());
        }

        return new self($settings, $sealed, array_values(array_filter($sources)));
    }

    /**
     * Secrets for one module, scoped to the prefixes its manifest declares (D48 G4). Until Core hands
     * each module its own instance at boot, the framework integration calls this with the manifest's
     * permissions.secrets.
     *
     * @param list<string> $declaredPrefixes
     */
    public function secretsFor(array $declaredPrefixes): Secrets
    {
        try {
            return new ScopedSecrets($declaredPrefixes, $this->sources);
        } catch (\InvalidArgumentException $e) {
            throw ContractViolation::validation($e->getMessage());
        }
    }

    /** @return list<mixed> */
    private static function list(mixed $v): array
    {
        return \is_array($v) && array_is_list($v) ? $v : throw ContractViolation::validation('configuration.definitions is a list.');
    }

    /** @return array<string, mixed> */
    private static function map(mixed $v): array
    {
        return \is_array($v) && ($v === [] || !array_is_list($v)) ? $v : throw ContractViolation::validation('Expected a map of names to values.');
    }
}
