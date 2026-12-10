<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Unit;

use SiloKit\Configuration\Tests\Doubles\Contexts;
use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;

/** SiloSettings: rules configuration.layers, history, sensitive, cache, audit. */
final class SettingsTest extends ConfigurationTestCase
{
    public function testValuesResolveFromTheMostSpecificLayer(): void
    {
        self::assertSame(10, $this->settings->value($this->app, 'shop.codes.daily_cap'), 'default');
        self::assertSame(7200, $this->settings->value($this->app, 'shop.payouts.cool_off_seconds'), 'application over default');
        self::assertSame('local', $this->settings->value($this->app, 'shop.storage.provider'));

        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 3, 'reason' => 'Pilot cap.'], self::key());
        self::assertSame(3, $this->settings->value($this->app, 'shop.codes.daily_cap'), 'silo over default; this process sees its change at once');
        self::assertSame(10, $this->settings->value(Contexts::service('SILO-OTHER'), 'shop.codes.daily_cap'), 'another Silo keeps the default');

        $view = $this->settings->setting($this->app, 'shop.codes.daily_cap');
        self::assertSame(['value' => 3, 'source' => 'silo'], ['value' => $view['value'], 'source' => $view['source']]);
        self::assertSame(['default', 'silo'], array_column($view['layers'], 'layer'));
        self::assertSame(1, $view['layers'][1]['version']);
        self::assertSame('READ', end($this->authorizer->requests)->action);
        self::assertSame(['key' => 'shop.codes.daily_cap', 'owner' => 'shop'], end($this->authorizer->requests)->attributes);
    }

    public function testEverySettingIsListedWithItsLayers(): void
    {
        $all = $this->settings->settings($this->app);
        self::assertSame(['shop.codes.daily_cap', 'shop.payouts.cool_off_seconds', 'shop.payouts.minimum', 'shop.safety.blocked_terms',
            'shop.storage.credentials', 'shop.storage.provider'], array_column($all, 'key'));
        $cool = $all[1];
        self::assertSame([7200, 'application'], [$cool['value'], $cool['source']]);
        self::assertSame([['layer' => 'default', 'value' => 86400, 'version' => null, 'updated_at' => null],
            ['layer' => 'application', 'value' => 7200, 'version' => null, 'updated_at' => null]], $cool['layers']);
    }

    public function testChangesAreVersionedAuditedAndPublishedWithoutTheValue(): void
    {
        $v1 = $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'Pilot cap.'], self::key());
        self::assertSame(['set', 1, 5, null, null], [$v1['change'], $v1['version'], $v1['value'], $v1['previous_value'], $v1['rolled_back_to']]);
        self::assertMatchesRegularExpression('/^stv_[0-9A-HJKMNP-TV-Z]{26}$/', $v1['version_id']);
        self::assertSame($this->app->principal->id()->value, $v1['changed_by']);
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 8, 'reason' => 'More.'], self::key());
        $v3 = $this->settings->rollback($this->app, ['key' => 'shop.codes.daily_cap', 'version' => 1, 'reason' => 'Back.'], self::key());
        self::assertSame(['rollback', 3, 5, 8, 1], [$v3['change'], $v3['version'], $v3['value'], $v3['previous_value'], $v3['rolled_back_to']]);
        $v4 = $this->settings->clear($this->app, ['key' => 'shop.codes.daily_cap', 'reason' => 'Default again.'], self::key());
        self::assertSame(['clear', 4, null, 5], [$v4['change'], $v4['version'], $v4['value'], $v4['previous_value']]);
        self::assertSame(10, $this->settings->value($this->app, 'shop.codes.daily_cap'));
        $v5 = $this->settings->rollback($this->app, ['key' => 'shop.codes.daily_cap', 'version' => 2, 'reason' => 'Eight again.'], self::key());
        self::assertSame(8, $v5['value']);

        self::assertSame([5, 4, 3, 2, 1], array_column($this->settings->versions($this->app, 'shop.codes.daily_cap'), 'version'));
        self::assertSame(array_fill(0, 5, 'CONFIGURE'), $this->auditActions());
        self::assertSame(['value' => null], $this->work->audit[0]['before'], 'first change: nothing before');
        self::assertSame(['value' => 5], $this->work->audit[1]['before']);
        self::assertSame(['value' => 5, 'version' => 1, 'change' => 'set'], $this->work->audit[0]['after']);
        self::assertSame('Pilot cap.', $this->work->audit[0]['reason']);
        self::assertSame(array_fill(0, 10, 'SettingChanged'), $this->work->eventTypes(), 'a Silo-layer change publishes v1 and v2 (D51 S4)');
        self::assertSame([1, 2, 1, 2, 1, 2, 1, 2, 1, 2], array_map(static fn ($e) => $e->version, $this->work->events));
        self::assertSame(['key' => 'shop.codes.daily_cap', 'owner' => 'shop', 'layer' => 'silo', 'version' => 3, 'change' => 'rollback', 'sensitive' => false],
            $this->work->events[4]->data);
        self::assertSame(['key' => 'shop.codes.daily_cap', 'owner' => 'shop', 'layer' => 'silo', 'scope' => null, 'version' => 3, 'change' => 'rollback', 'sensitive' => false],
            $this->work->events[5]->data);
        foreach ($this->work->events as $e) {
            self::assertArrayNotHasKey('value', $e->data);
        }
        self::assertSame([1, 1, 2, 2, 3, 3, 4, 4, 5, 5], array_map(static fn ($e) => $e->aggregateSequence, $this->work->events));
    }

    public function testAReplayReturnsTheSameVersionAndAnotherRequestUnderTheKeyConflicts(): void
    {
        $key = self::key('replay');
        $first = $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x'], $key);
        self::assertSame($first, $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x'], $key));
        self::assertCount(1, $this->records->versions['SILO-SHOP']['shop.codes.daily_cap']);
        $this->expectExceptionObject(new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.'));
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 6, 'reason' => 'x'], $key);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: ErrorCode}> */
    public static function refusals(): iterable
    {
        yield 'value as string' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => '5', 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'value above max' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 1001, 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'float' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 5.0, 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'not overridable here' => ['set', ['key' => 'shop.storage.provider', 'value' => 's3', 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'reserved key' => ['set', ['key' => 'security.freeze.disabled', 'value' => true, 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'undefined key' => ['set', ['key' => 'shop.unknown.thing', 'value' => 1, 'reason' => 'x'], ErrorCode::ResourceNotFound];
        yield 'no reason' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 5], ErrorCode::ValidationFailed];
        yield 'blank reason' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => '  '], ErrorCode::ValidationFailed];
        yield 'server-owned field' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x', 'silo_id' => 'SILO-OTHER'], ErrorCode::ValidationFailed];
        yield 'change id on a plain setting' => ['set', ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C1'], ErrorCode::ValidationFailed];
        yield 'secret ref outside its prefix' => ['set', ['key' => 'shop.storage.credentials', 'value' => 'vault://payments/key', 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'a secret value instead of a reference' => ['set', ['key' => 'shop.storage.credentials', 'value' => 'AKIA0123456789', 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'duplicate list items' => ['set', ['key' => 'shop.safety.blocked_terms', 'value' => ['a', 'a'], 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'nothing to clear' => ['clear', ['key' => 'shop.codes.daily_cap', 'reason' => 'x'], ErrorCode::ValidationFailed];
        yield 'no such version' => ['rollback', ['key' => 'shop.codes.daily_cap', 'version' => 9, 'reason' => 'x'], ErrorCode::ResourceNotFound];
    }

    /** @param array<string, mixed> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusedChangesLeaveNoTrace(string $op, array $request, ErrorCode $code): void
    {
        try {
            $this->settings->{$op}($this->app, $request, self::key());
            self::fail('accepted');
        } catch (SiloKitException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
        }
        self::assertSame([], $this->records->versions);
        self::assertSame([], $this->work->events);
        self::assertSame([], $this->work->audit);
    }

    public function testADeniedChangeStoresNothing(): void
    {
        $this->authorizer->deny = ['CONFIGURE'];
        try {
            $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x'], self::key());
            self::fail('changed without CONFIGURE');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        self::assertSame([], $this->records->versions);
        self::assertSame([], $this->records->requests);
    }

    public function testASensitiveSettingNeedsAnApprovedChangeForExactlyThatValue(): void
    {
        $request = ['key' => 'shop.payouts.minimum', 'value' => ['amount' => '2500', 'currency' => 'ZAR'], 'reason' => 'Lower minimum.'];
        foreach ([$request, $request + ['change_id' => null], $request + ['change_id' => 'chg_01JFVR8Z0000000000000000C1']] as $r) {
            try {
                $this->settings->set($this->app, $r, self::key());
                self::fail('a sensitive change without approval');
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
            }
        }
        $digest = SettingRules::changeDigest(SiloId::of('SILO-SHOP'), 'shop.payouts.minimum', ['amount' => '2500', 'currency' => 'ZAR']);
        self::assertSame(['chg_01JFVR8Z0000000000000000C1', 'configuration', $digest], end($this->approvals->asked));
        $this->approvals->approved[] = ['chg_01JFVR8Z0000000000000000C1', 'configuration', $digest];

        try {
            $this->settings->set($this->app, ['value' => ['amount' => '2000', 'currency' => 'ZAR']] + $request + ['change_id' => 'chg_01JFVR8Z0000000000000000C1'], self::key());
            self::fail('an approval for another value');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        try {
            $this->settings->set(Contexts::service('SILO-OTHER'), $request + ['change_id' => 'chg_01JFVR8Z0000000000000000C1'], self::key());
            self::fail('an approval for another Silo');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        $v = $this->settings->set($this->app, $request + ['change_id' => 'chg_01JFVR8Z0000000000000000C1'], self::key());
        self::assertSame('chg_01JFVR8Z0000000000000000C1', $v['change_id']);
        self::assertTrue(end($this->work->events)->data['sensitive']);

        try {
            $this->settings->clear($this->app, ['key' => 'shop.payouts.minimum', 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C1'], self::key());
            self::fail('the approval for a value does not approve clearing');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        self::assertSame(SettingRules::changeDigest(SiloId::of('SILO-SHOP'), 'shop.payouts.minimum', null), end($this->approvals->asked)[2]);
    }

    public function testValuesAreCachedForAtMostTheStaleness(): void
    {
        $other = $this->settings(); // another process
        self::assertSame(10, $other->value($this->app, 'shop.codes.daily_cap'));
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 4, 'reason' => 'x'], self::key());
        $this->clock->set('2026-12-05T10:00:29Z');
        self::assertSame(10, $other->value($this->app, 'shop.codes.daily_cap'), 'still cached');
        $this->clock->set('2026-12-05T10:00:30Z');
        self::assertSame(4, $other->value($this->app, 'shop.codes.daily_cap'), 'stale after 30 seconds');

        $uncached = $this->settings(staleness: 0);
        $uncached->value($this->app, 'shop.codes.daily_cap');
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 6, 'reason' => 'x'], self::key());
        self::assertSame(6, $uncached->value($this->app, 'shop.codes.daily_cap'));
    }

    public function testAStoredValueThatNoLongerFitsFallsBackToTheNextLayer(): void
    {
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 900, 'reason' => 'x'], self::key());
        $defs = self::definitions();
        $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 950, 'reason' => 'x'], self::key());
        $defs[1]['max'] = 100; // a later release tightens the bound
        $tightened = new \SiloKit\Configuration\SiloSettings($this->work, $this->authorizer, $this->approvals, $this->clock, $this->records,
            new \SiloKit\Configuration\Definitions($defs), 30);
        self::assertSame(10, $tightened->value($this->app, 'shop.codes.daily_cap'));
        self::assertSame('default', $tightened->setting($this->app, 'shop.codes.daily_cap')['source']);
        try {
            $tightened->rollback($this->app, ['key' => 'shop.codes.daily_cap', 'version' => 1, 'reason' => 'x'], self::key());
            self::fail('rolled back to a value that no longer fits');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
            self::assertStringContainsString('no longer fits', $e->getMessage());
        }
        self::assertCount(2, $this->records->versions['SILO-SHOP']['shop.codes.daily_cap']);
    }

    public function testReadsNeedReadAndValueReadsAreNotPolicyChecked(): void
    {
        $this->authorizer->deny = ['READ'];
        self::assertSame(10, $this->settings->value($this->app, 'shop.codes.daily_cap'));
        foreach (['setting', 'versions'] as $op) {
            try {
                $this->settings->{$op}($this->app, 'shop.codes.daily_cap');
                self::fail("{$op} without READ");
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
            }
        }
        $this->expectException(SiloKitException::class);
        $this->settings->settings($this->app);
    }

    public function testAnUndefinedKeyIsNotFound(): void
    {
        $this->expectExceptionObject(new SiloKitException(ErrorCode::ResourceNotFound, 'No setting shop.nothing.here is defined.'));
        $this->settings->value($this->app, 'shop.nothing.here');
    }

    public function testVersionIdsAreSettingVersions(): void
    {
        $v = $this->settings->set($this->app, ['key' => 'shop.codes.daily_cap', 'value' => 5, 'reason' => 'x'], self::key());
        self::assertSame(IdType::SettingVersion, Id::of(IdType::SettingVersion, $v['version_id'])->type);
    }
}
