<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Conformance;

use Opis\JsonSchema\Validator;

final class ManifestConformanceTest extends ContractsTestCase
{
    public function testTheModuleManifestIsValidAndLeastPrivilege(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        self::assertTrue($v->validate($manifest, 'https://silokit.local/contracts/schemas/module/manifest.schema.json')->isValid());
        self::assertSame('optional', $manifest->class);
        self::assertSame('via_core_repositories', $manifest->permissions->database);
        self::assertSame([], $manifest->permissions->network_hosts);
        self::assertSame(['vault://configuration'], $manifest->permissions->secrets, 'its own master keys only');
        self::assertSame(['CONFIGURE', 'READ'], $manifest->permissions->actions);
        foreach ($manifest->capabilities as $c) {
            self::assertTrue(interface_exists($c->extension_contract), $c->extension_contract);
        }
    }

    public function testEveryPublishedEventIsInTheCatalogue(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'), true);
        self::assertSame(['SettingChanged'], $manifest['events']['publishes']);
        self::assertFileExists(self::dir() . '/events/SettingChanged.v1.schema.json');
    }
}
