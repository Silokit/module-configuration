<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Error\ContractViolation;

/**
 * The setting definitions an application and its modules declare at boot, with the application layer's
 * values (rules configuration.definition, configuration.layers). Everything is checked here, so a bad
 * definition or application value stops boot naming the key, instead of surfacing at the first read.
 */
final class Definitions
{
    /** @var array<string, array<string, mixed>> key => definition */
    private array $definitions = [];
    /** @var array<string, mixed> key => application value */
    private array $application = [];

    /**
     * @param list<array<string, mixed>> $definitions contracts configuration/definition documents
     * @param array<string, mixed> $application key => value, from the deployment's runtime configuration
     */
    public function __construct(array $definitions, array $application = [])
    {
        foreach ($definitions as $d) {
            if (!\is_array($d)) {
                throw ContractViolation::validation('A setting definition is an object.');
            }
            $unknown = array_diff(array_keys($d), ['key', 'type', 'description', 'default', 'overridable_at', 'sensitive', 'min', 'max',
                'max_length', 'pattern', 'enum', 'max_items', 'item_max_length', 'currency', 'min_amount', 'max_amount', 'ref_prefix', 'scope_type']);
            if ($unknown !== []) {
                throw ContractViolation::validation('Unknown definition fields: ' . implode(', ', $unknown) . '.');
            }
            SettingRules::checkDefinition($d);
            if (isset($this->definitions[$d['key']])) {
                throw ContractViolation::validation("Setting {$d['key']} is defined twice.");
            }
            $this->definitions[$d['key']] = $d;
        }
        ksort($this->definitions);
        foreach ($application as $key => $value) {
            $d = $this->definitions[$key] ?? throw ContractViolation::validation("The application sets {$key}, which nothing defines.");
            if (!\in_array('application', $d['overridable_at'], true)) {
                throw ContractViolation::validation("Setting {$key} cannot be set by the application.");
            }
            try {
                $this->application[$key] = SettingRules::checkValue($d, $value);
            } catch (ContractViolation) {
                throw ContractViolation::validation("The application's value for {$key} does not fit its definition.");
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        return $this->definitions[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> by key */
    public function all(): array
    {
        return $this->definitions;
    }

    public function application(string $key): mixed
    {
        return $this->application[$key] ?? null;
    }
}
