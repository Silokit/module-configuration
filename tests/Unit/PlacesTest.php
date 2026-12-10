<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Unit;

use SiloKit\Configuration\Definitions;
use SiloKit\Configuration\SiloSettings;
use SiloKit\Contracts\Configuration\SettingRules;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\SiloId;

/** Settings per place inside a Silo (D51): rules configuration.scope, layers, history, sensitive, cache, audit. */
final class PlacesTest extends ConfigurationTestCase
{
    private const CARD = 'shop.payments.card_enabled';
    private const LIMIT = 'shop.orders.daily_limit';
    private const NOTE = 'shop.orders.note';
    private const PARK = 'branch:park-station';
    private const MBARE = 'branch:mbare';

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->placeSettings();
    }

    private function placeSettings(int $staleness = 30): SiloSettings
    {
        return new SiloSettings($this->work, $this->authorizer, $this->approvals, $this->clock, $this->records,
            new Definitions([...self::definitions(),
                ['key' => self::CARD, 'type' => 'boolean', 'description' => 'Card payments offered.', 'default' => true,
                    'overridable_at' => ['application', 'silo', 'scope'], 'sensitive' => false, 'scope_type' => 'branch'],
                ['key' => self::LIMIT, 'type' => 'money', 'description' => 'Most a customer spends per day.', 'default' => ['amount' => '500000', 'currency' => 'ZAR'],
                    'overridable_at' => ['silo', 'scope'], 'sensitive' => true, 'scope_type' => 'branch', 'currency' => 'ZAR', 'min_amount' => '0', 'max_amount' => '10000000'],
                ['key' => self::NOTE, 'type' => 'string', 'description' => 'Note shown at checkout.', 'default' => '',
                    'overridable_at' => ['scope'], 'sensitive' => false, 'scope_type' => 'branch', 'max_length' => 200],
            ]), $staleness);
    }

    private function set(string $key, mixed $value, ?string $scope = null): array
    {
        return $this->settings->set($this->app, ['key' => $key, 'value' => $value, 'reason' => 'x'] + ($scope === null ? [] : ['scope' => $scope]), self::key());
    }

    public function testAPlaceValueWinsAndEverythingElseFallsBackToTheSilo(): void
    {
        $this->set(self::CARD, true);
        $this->set(self::CARD, false, self::PARK);
        $this->set('shop.codes.daily_cap', 4);

        self::assertFalse($this->settings->value($this->app, self::CARD, self::PARK), 'the place wins');
        self::assertTrue($this->settings->value($this->app, self::CARD, self::MBARE), 'another place: the Silo');
        self::assertTrue($this->settings->value($this->app, self::CARD), 'no place named: the Silo');
        self::assertTrue($this->settings->value($this->app, self::CARD, 'store:park-station'), 'a place of another type: the Silo');
        self::assertSame(4, $this->settings->value($this->app, 'shop.codes.daily_cap', self::PARK), 'an unscoped setting ignores the place');

        $view = $this->settings->setting($this->app, self::CARD, self::PARK);
        self::assertSame([self::PARK, 'branch', false, 'scope'], [$view['scope'], $view['scope_type'], $view['value'], $view['source']]);
        self::assertSame(['default', 'silo', 'scope'], array_column($view['layers'], 'layer'));
        $other = $this->settings->setting($this->app, self::CARD, 'store:park-station');
        self::assertArrayNotHasKey('scope', $other, 'only a place of the definition\'s type is part of the view');
        self::assertSame(['default', 'silo'], array_column($other['layers'], 'layer'));

        $all = array_column($this->settings->settings($this->app, self::PARK), null, 'key');
        self::assertSame('scope', $all[self::CARD]['source']);
        self::assertSame(self::PARK, $all[self::NOTE]['scope']);
        self::assertArrayNotHasKey('scope', $all['shop.codes.daily_cap']);
    }

    public function testEachPlaceHasItsOwnHistory(): void
    {
        $this->set(self::CARD, false);
        $p1 = $this->set(self::CARD, false, self::PARK);
        $p2 = $this->set(self::CARD, true, self::PARK);
        self::assertSame([1, self::PARK, null], [$p1['version'], $p1['scope'], $p1['previous_value']], 'a place starts at version 1');
        self::assertSame([2, false], [$p2['version'], $p2['previous_value']]);
        self::assertArrayNotHasKey('scope', $this->settings->versions($this->app, self::CARD)[0], 'the Silo layer has no scope');
        self::assertSame([1], array_column($this->settings->versions($this->app, self::CARD), 'version'));
        self::assertSame([2, 1], array_column($this->settings->versions($this->app, self::CARD, self::PARK), 'version'));
        self::assertSame([], $this->settings->versions($this->app, self::CARD, self::MBARE));

        $p3 = $this->settings->rollback($this->app, ['key' => self::CARD, 'scope' => self::PARK, 'version' => 1, 'reason' => 'x'], self::key());
        self::assertSame(['rollback', 3, false, 1], [$p3['change'], $p3['version'], $p3['value'], $p3['rolled_back_to']]);
        $p4 = $this->settings->clear($this->app, ['key' => self::CARD, 'scope' => self::PARK, 'reason' => 'x'], self::key());
        self::assertSame(['clear', 4, null], [$p4['change'], $p4['version'], $p4['value']]);
        self::assertFalse($this->settings->value($this->app, self::CARD, self::PARK), 'cleared: the Silo\'s value applies');
        self::assertSame([1], array_column($this->settings->versions($this->app, self::CARD), 'version'), 'the Silo layer is untouched');
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function refusals(): iterable
    {
        yield 'a place on an unscoped setting' => ['set', ['key' => 'shop.codes.daily_cap', 'scope' => self::PARK, 'value' => 3, 'reason' => 'x']];
        yield 'a place of another type' => ['set', ['key' => self::CARD, 'scope' => 'store:park-station', 'value' => false, 'reason' => 'x']];
        yield 'a wildcard' => ['set', ['key' => self::CARD, 'scope' => 'branch:*', 'value' => false, 'reason' => 'x']];
        yield 'a scope that is not a string' => ['set', ['key' => self::CARD, 'scope' => ['branch:a'], 'value' => false, 'reason' => 'x']];
        yield 'no Silo layer to change' => ['set', ['key' => self::NOTE, 'value' => 'Hi', 'reason' => 'x']];
        yield 'nothing to clear at the place' => ['clear', ['key' => self::CARD, 'scope' => self::PARK, 'reason' => 'x']];
    }

    /** @param array<string, mixed> $request */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusedPlaceChangesLeaveNoTrace(string $op, array $request): void
    {
        try {
            $this->settings->{$op}($this->app, $request, self::key());
            self::fail('accepted');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ValidationFailed, $e->errorCode, $e->getMessage());
        }
        self::assertSame([], $this->records->versions);
        self::assertSame([], $this->work->events);
        self::assertSame([], $this->work->audit);
    }

    public function testReadsNamingAWrongPlaceAreRefused(): void
    {
        foreach ([
            fn () => $this->settings->value($this->app, self::CARD, 'branch:*'),
            fn () => $this->settings->versions($this->app, self::CARD, 'store:park-station'),
            fn () => $this->settings->versions($this->app, 'shop.codes.daily_cap', self::PARK),
            fn () => $this->settings->overrides($this->app, 'shop.codes.daily_cap'),
        ] as $i => $read) {
            try {
                $read();
                self::fail("read {$i} accepted");
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode, (string) $i);
            }
        }
    }

    public function testPolicyAuditAndEventsCarryThePlace(): void
    {
        $this->set(self::CARD, false, self::PARK);
        $request = end($this->authorizer->requests);
        self::assertSame(['CONFIGURE', ['key' => self::CARD, 'owner' => 'shop', 'scope' => self::PARK]], [$request->action, $request->attributes]);
        self::assertSame(['scope' => self::PARK, 'value' => null], $this->work->audit[0]['before']);
        self::assertSame(['scope' => self::PARK, 'value' => false, 'version' => 1, 'change' => 'set'], $this->work->audit[0]['after']);
        self::assertCount(1, $this->work->events, 'a place\'s change is v2 only');
        $event = $this->work->events[0];
        self::assertSame([2, self::CARD . '@' . self::PARK, 1], [$event->version, $event->aggregateId, $event->aggregateSequence]);
        self::assertSame(['key' => self::CARD, 'owner' => 'shop', 'layer' => 'scope', 'scope' => self::PARK, 'version' => 1, 'change' => 'set', 'sensitive' => false], $event->data);

        $this->settings->setting($this->app, self::CARD, self::PARK);
        self::assertSame(['READ', self::PARK], [end($this->authorizer->requests)->action, end($this->authorizer->requests)->attributes['scope']]);
        $this->authorizer->deny = ['READ'];
        try {
            $this->settings->overrides($this->app, self::CARD);
            self::fail('overrides without READ');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
    }

    public function testAnApprovalForOnePlaceApprovesNoOtherPlaceAndNotTheSilo(): void
    {
        $value = ['amount' => '50000', 'currency' => 'ZAR'];
        $digest = SettingRules::changeDigest(SiloId::of('SILO-SHOP'), self::LIMIT, $value, self::MBARE);
        self::assertNotSame(SettingRules::changeDigest(SiloId::of('SILO-SHOP'), self::LIMIT, $value), $digest);
        $this->approvals->approved[] = ['chg_01JFVR8Z0000000000000000C1', 'configuration', $digest];
        $request = ['key' => self::LIMIT, 'value' => $value, 'reason' => 'x', 'change_id' => 'chg_01JFVR8Z0000000000000000C1'];
        foreach ([$request, $request + ['scope' => self::PARK]] as $r) {
            try {
                $this->settings->set($this->app, $r, self::key());
                self::fail('approved elsewhere');
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
            }
        }
        $v = $this->settings->set($this->app, $request + ['scope' => self::MBARE], self::key());
        self::assertSame([self::MBARE, 'chg_01JFVR8Z0000000000000000C1'], [$v['scope'], $v['change_id']]);
        self::assertSame($value, $this->settings->value($this->app, self::LIMIT, self::MBARE));
    }

    public function testOverridesListThePlacesWithTheirOwnValue(): void
    {
        $this->set(self::CARD, false, self::PARK);
        $this->clock->set('2026-12-05T10:01:00Z');
        $this->set(self::CARD, false, self::MBARE);
        $this->set(self::CARD, true, 'branch:bulawayo');
        $this->settings->clear($this->app, ['key' => self::CARD, 'scope' => 'branch:bulawayo', 'reason' => 'x'], self::key());
        $this->set(self::CARD, true);

        $o = $this->settings->overrides($this->app, self::CARD);
        self::assertSame([self::CARD, 'SILO-SHOP', 'branch'], [$o['key'], $o['silo_id'], $o['scope_type']]);
        self::assertSame([self::MBARE, self::PARK], array_column($o['overrides'], 'scope'), 'sorted; a cleared place is not listed');
        self::assertSame([false, false], array_column($o['overrides'], 'value'));
        self::assertSame(['scope', 'value', 'version', 'updated_at'], array_keys($o['overrides'][0]));
        self::assertSame([], $this->settings->overrides($this->app, self::NOTE)['overrides']);
    }

    public function testValuesAreCachedPerPlaceAndAChangeDropsEveryPlace(): void
    {
        self::assertTrue($this->settings->value($this->app, self::CARD, self::PARK));
        $elsewhere = $this->placeSettings();
        $elsewhere->set($this->app, ['key' => self::CARD, 'scope' => self::PARK, 'value' => false, 'reason' => 'x'], self::key());
        self::assertTrue($this->settings->value($this->app, self::CARD, self::PARK), 'another process\'s change shows after the staleness');
        $this->clock->set('2026-12-05T10:00:30Z');
        self::assertFalse($this->settings->value($this->app, self::CARD, self::PARK));

        self::assertTrue($this->settings->value($this->app, self::CARD, self::MBARE));
        $this->settings->set($this->app, ['key' => self::CARD, 'scope' => self::MBARE, 'value' => false, 'reason' => 'x'], self::key());
        self::assertFalse($this->settings->value($this->app, self::CARD, self::MBARE), 'this process sees its own change at once');
    }

    public function testTheSameIdempotencyKeyForAnotherPlaceConflicts(): void
    {
        $key = self::key('place-replay');
        $first = $this->settings->set($this->app, ['key' => self::CARD, 'scope' => self::PARK, 'value' => false, 'reason' => 'x'], $key);
        self::assertSame($first, $this->settings->set($this->app, ['key' => self::CARD, 'scope' => self::PARK, 'value' => false, 'reason' => 'x'], $key));
        try {
            $this->settings->set($this->app, ['key' => self::CARD, 'scope' => self::MBARE, 'value' => false, 'reason' => 'x'], $key);
            self::fail('one key, two places');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::IdempotencyConflict, $e->errorCode);
        }
    }
}
