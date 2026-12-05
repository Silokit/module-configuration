<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Secrets;

use SiloKit\Contracts\Context\SiloContext;

/**
 * Somewhere secrets live: the Silo's sealed store, the environment, a key directory; later external
 * managers. ScopedSecrets checks the caller's prefixes before any source is asked.
 *
 * @internal
 */
interface SecretSource
{
    public function name(): string;

    /** @return string|null null when this source does not hold the reference */
    public function find(string $ref, ?SiloContext $context): ?string;
}
