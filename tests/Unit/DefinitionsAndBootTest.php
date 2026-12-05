<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Unit;

use SiloKit\Configuration\ConfigurationModule;
use SiloKit\Configuration\Definitions;
use SiloKit\Configuration\Tests\Doubles\Approvals;
use SiloKit\Configuration\Tests\Doubles\Authorizer;
use SiloKit\Configuration\Tests\Doubles\Clock;
use SiloKit\Configuration\Tests\Doubles\InMemorySettingRecords;
use SiloKit\Configuration\Tests\Doubles\Work;
use SiloKit\Contracts\Configuration\SecretStore;
use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Module\Services;
use SiloKit\Contracts\Secrets\Secrets;

/** Rules configuration.definition and layers at boot: a bad definition or application value stops boot. */
final class DefinitionsAndBootTest extends ConfigurationTestCase
{
    public function testBadDefinitionsAndApplicationValuesStopBoot(): void
    {
        $defs = self::definitions();
        $cases = [
            'duplicate' => [[...$defs, $defs[0]], []],
            'unknown field' => [[['secret' => true] + $defs[1]], []],
            'reserved key' => [[['key' => 'core.boot.mode'] + $defs[1]], []],
            'default out of bounds' => [[['default' => 0] + $defs[1]], []],
            'application value for an undefined key' => [$defs, ['shop.nothing.here' => 1]],
            'application value that does not fit' => [$defs, ['shop.payouts.cool_off_seconds' => 60]],
            'application value as a string' => [$defs, ['shop.payouts.cool_off_seconds' => '7200']],
            'application may not set it' => [$defs, ['shop.codes.daily_cap' => 5]],
        ];
        foreach ($cases as $why => [$d, $app]) {
            try {
                new Definitions($d, $app);
                self::fail("accepted: {$why}");
            } catch (ContractViolation) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(6, (new Definitions($defs, ['shop.storage.provider' => 's3']))->all());
    }

    public function testTheModuleBootsWithoutConnectingAndScopesSecrets(): void
    {
        $config = ['definitions' => self::definitions(), 'values' => ['shop.storage.provider' => 'gcs'], 'master_key_id' => 'k1',
            'secrets' => ['master' => ['k1' => self::MASTER]], 'secret_sources' => ['sealed', 'environment'],
            'environment_secrets' => ['vault://storage/aws' => 'SILOKIT_TEST_UNSET_VARIABLE']];
        $ext = ConfigurationModule::boot($this->services($config));
        self::assertInstanceOf(Settings::class, $ext->settings);
        self::assertInstanceOf(SecretStore::class, $ext->secretStore);
        $secrets = $ext->secretsFor(['vault://storage']);
        self::assertInstanceOf(Secrets::class, $secrets);
        self::assertNull($secrets->reveal('vault://storage/aws'));
        $this->expectException(SiloKitException::class);
        $secrets->reveal('vault://communications/dsn');
    }

    public function testBootRefusesMissingOrWeakKeysAndBadConfiguration(): void
    {
        $good = ['definitions' => self::definitions(), 'master_key_id' => 'k1', 'secrets' => ['master' => ['k1' => self::MASTER]]];
        $bad = [
            'no master key id' => array_diff_key($good, ['master_key_id' => 1]),
            'no master keys' => ['secrets' => []] + $good,
            'weak master key' => ['secrets' => ['master' => ['k1' => 'short']]] + $good,
            'unknown source' => ['secret_sources' => ['ldap']] + $good,
            'missing key directory' => ['secret_sources' => ['key_directory'], 'key_directory' => '/no/such/dir'] + $good,
            'staleness out of range' => ['max_staleness_seconds' => 7200] + $good,
            'definitions not a list' => ['definitions' => ['a' => 1]] + $good,
            'bad application value' => ['values' => ['shop.payouts.cool_off_seconds' => 1]] + $good,
        ];
        foreach ($bad as $why => $config) {
            try {
                ConfigurationModule::boot($this->services($config));
                self::fail("booted with {$why}");
            } catch (SiloKitException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function services(array $config): Services
    {
        return new class ($config, $this->work, $this->authorizer, $this->approvals, $this->clock) implements Services {
            public function __construct(private readonly array $config, private readonly Work $work, private readonly Authorizer $authorizer,
                private readonly Approvals $approvals, private readonly Clock $clock)
            {
            }

            public function clock(): \SiloKit\Contracts\Time\Clock { return $this->clock; }
            public function work(): \SiloKit\Contracts\Database\SiloWork { return $this->work; }
            public function authorization(): \SiloKit\Contracts\Policy\Authorization { return $this->authorizer; }
            public function approvedChanges(): \SiloKit\Contracts\Change\ApprovedChanges { return $this->approvals; }
            public function environment(): string { return 'production'; }
            public function config(): array { return $this->config; }
            public function ownSessionAuthorization(): \SiloKit\Contracts\Policy\Authorization { throw new \LogicException('not used'); }
            public function ownSessionAudit(): \SiloKit\Contracts\Audit\AuditWriter { throw new \LogicException('not used'); }
            public function hub(): \PDO { throw new \LogicException('not used'); }
            public function freezes(): \SiloKit\Contracts\Security\FreezeCheck { throw new \LogicException('not used'); }
            public function signals(): \SiloKit\Contracts\Security\SecuritySignals { throw new \LogicException('not used'); }
            public function recoveryPause(): \SiloKit\Contracts\Recovery\RecoveryPause { throw new \LogicException('not used'); }
            public function securityMode(): string { throw new \LogicException('not used'); }
            public function connectionFor(\SiloKit\Contracts\Identifier\SiloId $siloId): string { throw new \LogicException('not used'); }
            public function platformSiloId(): \SiloKit\Contracts\Identifier\SiloId { throw new \LogicException('not used'); }
        };
    }
}
