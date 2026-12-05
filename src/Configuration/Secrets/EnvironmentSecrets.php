<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Secrets;

use SiloKit\Contracts\Context\SiloContext;

/**
 * Deployment-wide secrets from environment variables, by an explicit map (reference => variable name),
 * so no other variable can ever be read through a reference.
 */
final class EnvironmentSecrets implements SecretSource
{
    /** @param array<string, string> $map vault reference => environment variable */
    public function __construct(private readonly array $map, private readonly ?\Closure $read = null)
    {
        foreach ($map as $ref => $var) {
            if (!\is_string($var) || preg_match('/^[A-Z][A-Z0-9_]{0,127}$/D', $var) !== 1) {
                throw new \InvalidArgumentException('Environment secrets map references to UPPER_CASE variable names.');
            }
        }
    }

    public function name(): string
    {
        return 'environment';
    }

    public function find(string $ref, ?SiloContext $context): ?string
    {
        $var = $this->map[$ref] ?? null;
        if ($var === null) {
            return null;
        }
        $value = $this->read !== null ? ($this->read)($var) : ($_SERVER[$var] ?? $_ENV[$var] ?? getenv($var));

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
