<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Configuration\Definitions;
use SiloKit\Configuration\Secrets\SealedSecrets;
use SiloKit\Configuration\SiloSettings;
use SiloKit\Configuration\Tests\Doubles\Approvals;
use SiloKit\Configuration\Tests\Doubles\Authorizer;
use SiloKit\Configuration\Tests\Doubles\Clock;
use SiloKit\Configuration\Tests\Doubles\Contexts;
use SiloKit\Configuration\Tests\Doubles\InMemorySettingRecords;
use SiloKit\Configuration\Tests\Doubles\Work;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

abstract class ConfigurationTestCase extends TestCase
{
    protected const MASTER = 'master-key-0123456789abcdefghijklmnopq';

    protected InMemorySettingRecords $records;
    protected Work $work;
    protected Authorizer $authorizer;
    protected Approvals $approvals;
    protected Clock $clock;
    protected SiloSettings $settings;
    protected SealedSecrets $sealed;
    protected SiloContext $app;

    protected function setUp(): void
    {
        $this->records = new InMemorySettingRecords();
        $this->work = new Work($this->records);
        $this->authorizer = new Authorizer();
        $this->approvals = new Approvals();
        $this->clock = new Clock('2026-12-05T10:00:00Z');
        $this->settings = $this->settings();
        $this->sealed = $this->sealed();
        $this->app = Contexts::service('SILO-SHOP');
    }

    protected function settings(array $application = ['shop.payouts.cool_off_seconds' => 7200], int $staleness = 30): SiloSettings
    {
        return new SiloSettings($this->work, $this->authorizer, $this->approvals, $this->clock, $this->records,
            new Definitions(self::definitions(), $application), $staleness);
    }

    /** @param array<string, string>|null $masters */
    protected function sealed(?array $masters = null, string $current = 'k1'): SealedSecrets
    {
        return new SealedSecrets($this->work, $this->authorizer, $this->clock, $this->records, $masters ?? ['k1' => self::MASTER], $current);
    }

    /** @return list<array<string, mixed>> */
    protected static function definitions(): array
    {
        return [
            ['key' => 'shop.payouts.cool_off_seconds', 'type' => 'duration_seconds', 'description' => 'Cool-off before a payment is payable.',
                'default' => 86400, 'overridable_at' => ['application', 'silo'], 'sensitive' => true, 'min' => 3600, 'max' => 7776000],
            ['key' => 'shop.codes.daily_cap', 'type' => 'integer', 'description' => 'Codes per address per day.', 'default' => 10,
                'overridable_at' => ['silo'], 'sensitive' => false, 'min' => 1, 'max' => 1000],
            ['key' => 'shop.safety.blocked_terms', 'type' => 'string_list', 'description' => 'Words a message may not contain.', 'default' => [],
                'overridable_at' => ['silo'], 'sensitive' => false, 'max_items' => 100, 'item_max_length' => 50],
            ['key' => 'shop.payouts.minimum', 'type' => 'money', 'description' => 'Smallest payout.', 'default' => ['amount' => '5000', 'currency' => 'ZAR'],
                'overridable_at' => ['silo'], 'sensitive' => true, 'currency' => 'ZAR', 'min_amount' => '0', 'max_amount' => '10000000'],
            ['key' => 'shop.storage.provider', 'type' => 'string', 'description' => 'Where files are kept.', 'default' => 'local',
                'overridable_at' => ['application'], 'sensitive' => false, 'max_length' => 10, 'enum' => ['local', 's3', 'gcs']],
            ['key' => 'shop.storage.credentials', 'type' => 'secret_ref', 'description' => 'Storage credentials.', 'default' => 'vault://storage/default',
                'overridable_at' => ['silo'], 'sensitive' => false, 'ref_prefix' => 'vault://storage'],
        ];
    }

    protected static function key(string $suffix = ''): IdempotencyKey
    {
        return IdempotencyKey::of('config-test-key-' . ($suffix === '' ? bin2hex(random_bytes(6)) : $suffix));
    }

    /** @return list<string> */
    protected function auditActions(): array
    {
        return array_column($this->work->audit, 'action');
    }
}
