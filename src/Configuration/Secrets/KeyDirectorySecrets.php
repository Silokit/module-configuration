<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Secrets;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Secrets\SecretRules;

/**
 * Deployment-wide secrets as files in a directory outside the web root, as Core's audit signing keys
 * are kept: vault://storage/aws is the file <dir>/storage/aws. The reference can never leave the
 * directory (no "..", no absolute paths, no links).
 */
final class KeyDirectorySecrets implements SecretSource
{
    private readonly string $dir;

    public function __construct(string $dir)
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException('The secrets key directory does not exist.');
        }
        $this->dir = $real;
    }

    public function name(): string
    {
        return 'key_directory';
    }

    public function find(string $ref, ?SiloContext $context): ?string
    {
        if (!SecretRules::isRef($ref) || preg_match('#^vault://([A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)$#D', $ref, $m) !== 1) {
            return null;
        }
        $path = $this->dir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $m[1]);
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || !str_starts_with($real, $this->dir . \DIRECTORY_SEPARATOR)) {
            return null;
        }
        $value = file_get_contents($real);

        return $value === false || $value === '' ? null : rtrim($value, "\r\n");
    }
}
