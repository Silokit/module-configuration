<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Conformance;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use SiloKit\Configuration\Definitions;
use SiloKit\Configuration\Secrets\SealedSecrets;
use SiloKit\Configuration\SiloSettings;
use SiloKit\Configuration\Tests\Doubles\Approvals;
use SiloKit\Configuration\Tests\Doubles\Authorizer;
use SiloKit\Configuration\Tests\Doubles\Clock;
use SiloKit\Configuration\Tests\Doubles\Contexts;
use SiloKit\Configuration\Tests\Doubles\InMemorySettingRecords;
use SiloKit\Configuration\Tests\Doubles\Work;
use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Identifier\SiloId;

/**
 * The module against the pinned contracts: every document it returns and every event it publishes is
 * valid; the vectors' definitions boot; the migration's key check is the key schema's.
 */
final class DocumentsConformanceTest extends ContractsTestCase
{
    public function testEveryDocumentAndEventValidates(): void
    {
        $records = new InMemorySettingRecords();
        $work = new Work($records);
        $approvals = new Approvals();
        $clock = new Clock('2026-12-05T10:00:00Z');
        $vectors = self::json('conformance/vectors/configuration.json');
        $definitions = new Definitions(array_values($vectors['definitions_by_key']), ['shop.payouts.cool_off_seconds' => 7200]);
        $settings = new SiloSettings($work, new Authorizer(), $approvals, $clock, $records, $definitions);
        $sealed = new SealedSecrets($work, new Authorizer(), $clock, $records, ['k1' => str_repeat('m', 32)], 'k1');
        $app = Contexts::service('SILO-SHOP');
        $key = static fn (): IdempotencyKey => IdempotencyKey::of('conformance-' . bin2hex(random_bytes(8)));

        $docs = [];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.codes.daily_cap', 'value' => 4, 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.safety.blocked_terms', 'value' => ['spam'], 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->clear($app, ['key' => 'shop.codes.daily_cap', 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->rollback($app, ['key' => 'shop.codes.daily_cap', 'version' => 1, 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->rollback($app, ['key' => 'shop.codes.daily_cap', 'version' => 2, 'reason' => 'back to cleared'], $key())];
        $money = ['amount' => '2500', 'currency' => 'ZAR'];
        $approvals->approved[] = ['chg_01JFVR8Z0000000000000000C1', 'configuration', SettingRules::changeDigest(SiloId::of('SILO-SHOP'), 'shop.payouts.minimum', $money)];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.payouts.minimum', 'value' => $money, 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C1'], $key())];
        $approvals->approved[] = ['chg_01JFVR8Z0000000000000000C2', 'configuration', SettingRules::changeDigest(SiloId::of('SILO-SHOP'), 'shop.storage.credentials', 'vault://storage/aws')];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.storage.credentials', 'value' => 'vault://storage/aws', 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C2'], $key())];
        // D51: places. card_enabled and daily_limit are scoped to `branch`.
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.payments.card_enabled', 'scope' => 'branch:park-station', 'value' => false, 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.payments.card_enabled', 'scope' => 'branch:mbare', 'value' => false, 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->clear($app, ['key' => 'shop.payments.card_enabled', 'scope' => 'branch:mbare', 'reason' => 'x'], $key())];
        $docs[] = ['version', $settings->rollback($app, ['key' => 'shop.payments.card_enabled', 'scope' => 'branch:mbare', 'version' => 1, 'reason' => 'x'], $key())];
        $limit = ['amount' => '50000', 'currency' => 'ZAR'];
        $approvals->approved[] = ['chg_01JFVR8Z0000000000000000C3', 'configuration', SettingRules::changeDigest(SiloId::of('SILO-SHOP'), 'shop.orders.daily_limit', $limit, 'branch:mbare')];
        $docs[] = ['version', $settings->set($app, ['key' => 'shop.orders.daily_limit', 'scope' => 'branch:mbare', 'value' => $limit, 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C3'], $key())];
        $docs[] = ['setting', $settings->setting($app, 'shop.payments.card_enabled', 'branch:park-station')];
        $docs[] = ['setting', $settings->setting($app, 'shop.payments.card_enabled', 'store:park-station')];
        foreach ($settings->settings($app, 'branch:mbare') as $s) {
            $docs[] = ['setting', $s];
        }
        foreach ($settings->versions($app, 'shop.payments.card_enabled', 'branch:mbare') as $v) {
            $docs[] = ['version', $v];
        }
        $docs[] = ['overrides', $settings->overrides($app, 'shop.payments.card_enabled')];
        $docs[] = ['overrides', $settings->overrides($app, 'shop.orders.note')];
        foreach ($settings->settings($app) as $s) {
            $docs[] = ['setting', $s];
        }
        foreach ($settings->versions($app, 'shop.codes.daily_cap') as $v) {
            $docs[] = ['version', $v];
        }
        $docs[] = ['secret-status', $sealed->status($app, 'vault://storage/aws')];
        $docs[] = ['secret-status', $sealed->set($app, ['ref' => 'vault://storage/aws', 'value' => 'v', 'reason' => 'x'], $key())];
        $docs[] = ['secret-status', $sealed->clear($app, ['ref' => 'vault://storage/aws', 'reason' => 'x'], $key())];

        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        $check = function (mixed $doc, string $schema) use ($v): void {
            $r = $v->validate(json_decode(json_encode($doc)), "https://silokit.local/contracts/{$schema}");
            self::assertTrue($r->isValid(), $schema . ' ' . json_encode($r->error() === null ? [] : (new ErrorFormatter())->format($r->error())) . ' ' . json_encode($doc));
        };
        foreach ($docs as [$schema, $doc]) {
            $check($doc, "schemas/configuration/{$schema}.schema.json");
        }
        foreach ($vectors['definitions_by_key'] as $d) {
            $check($d, 'schemas/configuration/definition.schema.json');
        }
        self::assertCount(7 * 2 + 5, $work->events, 'Silo-layer changes publish v1 and v2; a place\'s change only v2');
        foreach ($work->events as $event) {
            $check($event->data, "events/{$event->type}.v{$event->version}.schema.json");
        }
    }

    public function testTheMigrationChecksKeysAsTheContractDoes(): void
    {
        $sql = (string) file_get_contents(\dirname(__DIR__, 2) . '/database/migrations/silo/0001_settings.sql');
        $schema = self::json('schemas/configuration/key.schema.json');
        self::assertStringContainsString("key ~ '" . $schema['pattern'] . "'", $sql);
        self::assertStringContainsString("key !~ '" . $schema['not']['pattern'] . "'", $sql);
        self::assertStringContainsString('char_length(key) <= ' . $schema['maxLength'], $sql);
        $scope = self::json('schemas/configuration/scope-ref.schema.json');
        self::assertStringContainsString("scope ~ '" . $scope['pattern'] . "'", (string) file_get_contents(\dirname(__DIR__, 2) . '/database/migrations/silo/0002_setting_scopes.sql'));
        $secretRef = self::json('schemas/common/secret-ref.schema.json');
        self::assertStringContainsString("ref ~ '" . $secretRef['pattern'] . "'", $sql);
    }
}
