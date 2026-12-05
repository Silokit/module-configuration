<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Secrets;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Secrets\SecretRules;
use SiloKit\Contracts\Secrets\Secrets;

/**
 * contracts Secrets for one module (D48 G4): only references under the prefixes its manifest declares,
 * looked up in the configured sources in order; the first that holds it wins.
 */
final class ScopedSecrets implements Secrets
{
    /**
     * @param list<string> $prefixes the module manifest's permissions.secrets
     * @param list<SecretSource> $sources
     */
    public function __construct(private readonly array $prefixes, private readonly array $sources)
    {
        foreach ($prefixes as $p) {
            if (!SecretRules::isRef($p)) {
                throw new \InvalidArgumentException('A declared secret prefix is a vault reference.');
            }
        }
    }

    public function reveal(string $ref, ?SiloContext $context = null): ?string
    {
        if (!SecretRules::isRef($ref)) {
            throw ContractViolation::validation('A secret is named by a vault:// reference.');
        }
        if (!SecretRules::revealAllowed($this->prefixes, $ref)) {
            throw new SiloKitException(ErrorCode::PolicyDenied, "{$ref} is outside this module's declared secrets.");
        }
        foreach ($this->sources as $source) {
            $value = $source->find($ref, $context);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }
}
