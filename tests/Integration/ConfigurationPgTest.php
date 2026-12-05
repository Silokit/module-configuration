<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Integration;

use SiloKit\Contracts\Json\CanonicalJson;
use SiloKit\Configuration\Definitions;
use SiloKit\Configuration\Postgres\PgRecords;
use SiloKit\Configuration\Secrets\SealedSecrets;
use SiloKit\Configuration\SiloSettings;
use SiloKit\Configuration\Tests\Doubles\Approvals;
use SiloKit\Configuration\Tests\Doubles\Authorizer;
use SiloKit\Configuration\Tests\Doubles\Contexts;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * Rules configuration.* against the real Silo database: row-level security keeps each Silo's settings
 * and secrets apart, values round-trip through jsonb, a secret through bytea, and Silo migration 0001
 * refuses what the rules forbid (edited or removed versions, gaps, reserved keys, floats).
 */
final class ConfigurationPgTest extends PgTestCase
{
    private SiloSettings $settings;
    private SealedSecrets $sealed;

    protected function setUp(): void
    {
        $defs = [
            ['key' => 'shop.codes.daily_cap', 'type' => 'integer', 'description' => 'Cap.', 'default' => 10, 'overridable_at' => ['silo'], 'sensitive' => false, 'min' => 1, 'max' => 1000],
            ['key' => 'shop.safety.blocked_terms', 'type' => 'string_list', 'description' => 'Terms.', 'default' => [], 'overridable_at' => ['silo'], 'sensitive' => false,
                'max_items' => 10, 'item_max_length' => 20],
            ['key' => 'shop.payouts.minimum_display', 'type' => 'money', 'description' => 'Shown minimum.', 'default' => ['amount' => '5000', 'currency' => 'ZAR'],
                'overridable_at' => ['silo'], 'sensitive' => false, 'currency' => 'ZAR', 'min_amount' => '0', 'max_amount' => '100000'],
        ];
        $this->settings = new SiloSettings(self::work(), new Authorizer(), new Approvals(), self::$clock, new PgRecords(), new Definitions($defs), 0);
        $this->sealed = new SealedSecrets(self::work(), new Authorizer(), self::$clock, new PgRecords(), ['k1' => str_repeat('m', 32)], 'k1');
    }

    public function testSettingsRoundTripWithHistoryAndStayInTheirSilo(): void
    {
        $a = Contexts::service('SILO-CONF-A');
        $key = self::key();
        $v1 = $this->settings->set($a, ['key' => 'shop.codes.daily_cap', 'value' => 4, 'reason' => 'Pilot.'], $key);
        // JSON objects are unordered and jsonb reorders keys: a replay has the same members, in canonical order.
        self::assertSame(CanonicalJson::encode($v1), CanonicalJson::encode($this->settings->set($a, ['key' => 'shop.codes.daily_cap', 'value' => 4, 'reason' => 'Pilot.'], $key)), 'replayed');
        $this->settings->set($a, ['key' => 'shop.safety.blocked_terms', 'value' => ['spam', 'scam'], 'reason' => 'x'], self::key());
        $this->settings->set($a, ['key' => 'shop.payouts.minimum_display', 'value' => ['amount' => '2500', 'currency' => 'ZAR'], 'reason' => 'x'], self::key());
        $this->settings->set($a, ['key' => 'shop.codes.daily_cap', 'value' => 6, 'reason' => 'x'], self::key());
        $this->settings->rollback($a, ['key' => 'shop.codes.daily_cap', 'version' => 1, 'reason' => 'x'], self::key());

        self::assertSame(4, $this->settings->value($a, 'shop.codes.daily_cap'));
        self::assertSame(['spam', 'scam'], $this->settings->value($a, 'shop.safety.blocked_terms'));
        self::assertSame(['amount' => '2500', 'currency' => 'ZAR'], $this->settings->value($a, 'shop.payouts.minimum_display'));
        self::assertSame([3, 2, 1], array_column($this->settings->versions($a, 'shop.codes.daily_cap'), 'version'));
        self::assertSame(10, $this->settings->value(Contexts::service('SILO-CONF-B'), 'shop.codes.daily_cap'), 'another Silo sees the default');
        self::assertSame([], $this->settings->versions(Contexts::service('SILO-CONF-B'), 'shop.codes.daily_cap'));
        self::assertSame(5, (int) self::$admin->query("SELECT count(*) FROM silokit_outbox_messages WHERE event->>'event_type' = 'SettingChanged'")->fetchColumn());
    }

    public function testSecretsAreSealedInTheDatabaseAndStayInTheirSilo(): void
    {
        $a = Contexts::service('SILO-CONF-C');
        $this->sealed->set($a, ['ref' => 'vault://storage/aws', 'value' => 'pg-secret-value', 'reason' => 'x'], self::key());
        $raw = (string) self::$admin->query("SELECT encode(sealed, 'hex') FROM configuration_secrets WHERE ref = 'vault://storage/aws'")->fetchColumn();
        self::assertStringNotContainsString(bin2hex('pg-secret-value'), $raw);
        self::assertStringNotContainsString('pg-secret-value', (string) self::$admin->query('SELECT string_agg(result::text, \'\') FROM configuration_requests')->fetchColumn());
        self::assertSame('pg-secret-value', $this->sealed->find('vault://storage/aws', $a));
        self::assertNull($this->sealed->find('vault://storage/aws', Contexts::service('SILO-CONF-D')));
        self::assertFalse($this->sealed->status(Contexts::service('SILO-CONF-D'), 'vault://storage/aws')['set']);
        $this->sealed->set($a, ['ref' => 'vault://storage/aws', 'value' => 'replaced', 'reason' => 'x'], self::key());
        self::assertSame('replaced', $this->sealed->find('vault://storage/aws', $a));
        $this->sealed->clear($a, ['ref' => 'vault://storage/aws', 'reason' => 'x'], self::key());
        self::assertNull($this->sealed->find('vault://storage/aws', $a));
    }

    public function testTheDatabaseRefusesWhatTheRulesForbid(): void
    {
        $a = Contexts::service('SILO-CONF-E');
        $v = $this->settings->set($a, ['key' => 'shop.codes.daily_cap', 'value' => 4, 'reason' => 'x'], self::key());
        $insert = "INSERT INTO configuration_versions (silo_id, version_id, key, version, change, value, reason, changed_by)
            VALUES ('SILO-CONF-E', ?, ?, ?, 'set', ?::jsonb, 'x', ?)";
        $id = static fn (): string => \SiloKit\Contracts\Identifier\Id::generate(\SiloKit\Contracts\Identifier\IdType::SettingVersion)->value;
        foreach ([
            ["UPDATE configuration_versions SET value = '5'::jsonb WHERE version_id = ?", [$v['version_id']]],
            ['DELETE FROM configuration_versions WHERE version_id = ?', [$v['version_id']]],
            [$insert, [$id(), 'shop.codes.daily_cap', 3, '5', $v['changed_by']]],
            [$insert, [$id(), 'security.freeze.disabled', 1, 'true', $v['changed_by']]],
            [$insert, [$id(), 'shop.other.value', 1, '1.5', $v['changed_by']]],
        ] as [$sql, $params]) {
            try {
                self::$admin->prepare($sql)->execute($params);
                self::fail("accepted: {$sql} " . json_encode($params));
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode(), $sql . ' ' . $e->getMessage());
            }
        }
        try {
            $this->settings->set($a, ['key' => 'shop.codes.daily_cap', 'value' => 9999, 'reason' => 'x'], self::key());
            self::fail('out of bounds');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
        }
    }

    private static function key(): IdempotencyKey
    {
        return IdempotencyKey::of('pg-config-' . bin2hex(random_bytes(8)));
    }
}
