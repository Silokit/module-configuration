<?php

declare(strict_types=1);

namespace SiloKit\Configuration;

use SiloKit\Contracts\Module\Extension;

/**
 * Registry entry for the configuration module: `$kit->extension('configuration')`.
 * Skeleton only. Its capabilities come after its contracts are drafted in Silokit/contracts.
 */
final class ConfigurationExtension implements Extension
{
    public static function name(): string
    {
        return 'configuration';
    }
}
