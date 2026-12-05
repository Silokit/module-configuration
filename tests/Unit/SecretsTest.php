<?php

declare(strict_types=1);

namespace SiloKit\Configuration\Tests\Unit;

use SiloKit\Configuration\Secrets\EnvironmentSecrets;
use SiloKit\Configuration\Secrets\KeyDirectorySecrets;
use SiloKit\Configuration\Secrets\ScopedSecrets;
use SiloKit\Configuration\Tests\Doubles\Contexts;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\SiloId;
use SiloKit\Contracts\Secrets\SecretRules;

/** The sealed store and Secrets: rule configuration.secrets (D48 G3, G4). */
final class SecretsTest extends ConfigurationTestCase
{
    private const VALUE = 'aws-secret-EXAMPLE-0123456789';

    public function testAStoredSecretIsSealedAndOnlyItsStatusIsEverReturned(): void
    {
        $status = $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => self::VALUE, 'reason' => 'New key.'], self::key());
        self::assertSame(['ref' => 'vault://storage/aws', 'silo_id' => 'SILO-SHOP', 'set' => true,
            'fingerprint' => SecretRules::fingerprint(self::MASTER, SiloId::of('SILO-SHOP'), self::VALUE),
            'set_by' => $this->app->principal->id()->value, 'set_at' => '2026-12-05T10:00:00Z'], $status);
        self::assertSame($status, $this->sealed->status($this->app, 'vault://storage/aws'));

        $row = $this->records->secrets['SILO-SHOP']['vault://storage/aws'];
        self::assertStringNotContainsString(self::VALUE, $row['sealed']);
        self::assertStringNotContainsString(self::VALUE, serialize($this->records->requests), 'the idempotency record holds no value');
        $plain = \SiloKit\Contracts\Json\CanonicalJson::digest(['reason' => 'New key.', 'ref' => 'vault://storage/aws', 'value' => self::VALUE]);
        self::assertNotSame($plain, reset($this->records->requests)['request_hash'], 'keyed: a guess at the value cannot be checked against it');
        self::assertStringNotContainsString('EXAMPLE', json_encode($this->work->audit));
        self::assertSame(['set' => false, 'fingerprint' => null], $this->work->audit[0]['before']);
        self::assertSame(['set' => true, 'fingerprint' => $status['fingerprint']], $this->work->audit[0]['after']);
        self::assertSame([], $this->work->events, 'secret changes are audited, not published');
        self::assertSame(['CONFIGURE', 'secret', 'vault://storage/aws'], [$this->authorizer->requests[0]->action, $this->authorizer->requests[0]->resourceType,
            $this->authorizer->requests[0]->resourceId]);

        self::assertSame(self::VALUE, $this->sealed->find('vault://storage/aws', $this->app));
        self::assertNull($this->sealed->find('vault://storage/aws', Contexts::service('SILO-OTHER')), 'per Silo');
        self::assertNull($this->sealed->find('vault://storage/aws', null), 'the sealed store needs a Silo');
    }

    public function testReplacingErasesTheOldValueAndClearingRemovesIt(): void
    {
        $first = $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'old-value', 'reason' => 'x'], self::key());
        $old = $this->records->secrets['SILO-SHOP']['vault://storage/aws']['sealed'];
        $second = $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'new-value', 'reason' => 'Rotated.'], self::key());
        self::assertNotSame($first['fingerprint'], $second['fingerprint']);
        self::assertNotSame($old, $this->records->secrets['SILO-SHOP']['vault://storage/aws']['sealed']);
        self::assertSame('new-value', $this->sealed->find('vault://storage/aws', $this->app));
        self::assertSame(['set' => true, 'fingerprint' => $first['fingerprint']], $this->work->audit[1]['before']);

        $cleared = $this->sealed->clear($this->app, ['ref' => 'vault://storage/aws', 'reason' => 'Provider removed.'], self::key());
        self::assertSame(['set' => false, 'fingerprint' => null, 'set_by' => null, 'set_at' => null],
            array_intersect_key($cleared, array_flip(['set', 'fingerprint', 'set_by', 'set_at'])));
        self::assertNull($this->sealed->find('vault://storage/aws', $this->app));
        self::assertSame(['CONFIGURE', 'CONFIGURE', 'CONFIGURE'], $this->auditActions());
        try {
            $this->sealed->clear($this->app, ['ref' => 'vault://storage/aws', 'reason' => 'again'], self::key());
            self::fail('cleared a secret that is not there');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::ResourceNotFound, $e->errorCode);
        }
    }

    public function testAReplayReturnsTheStatusAndAnotherValueUnderTheKeyConflicts(): void
    {
        $key = self::key('secret-replay');
        $first = $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'v1', 'reason' => 'x'], $key);
        $this->clock->set('2026-12-05T11:00:00Z');
        self::assertSame($first, $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'v1', 'reason' => 'x'], $key));
        self::assertCount(1, $this->work->audit);
        $this->expectExceptionObject(new SiloKitException(ErrorCode::IdempotencyConflict, 'This idempotency key was used for a different request.'));
        $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'v2', 'reason' => 'x'], $key);
    }

    public function testInvalidRequestsAndDeniedChangesStoreNothing(): void
    {
        foreach ([['ref' => 'storage/aws', 'value' => 'x', 'reason' => 'x'], ['ref' => 'vault://storage/../payments', 'value' => 'x', 'reason' => 'x'],
            ['ref' => 'vault://storage/aws', 'value' => '', 'reason' => 'x'], ['ref' => 'vault://storage/aws', 'value' => str_repeat('a', 65537), 'reason' => 'x'],
            ['ref' => 'vault://storage/aws', 'value' => 'x'], ['ref' => 'vault://storage/aws', 'value' => 'x', 'reason' => 'x', 'set_by' => 'me']] as $bad) {
            try {
                $this->sealed->set($this->app, $bad, self::key());
                self::fail('accepted ' . json_encode(array_keys($bad)));
            } catch (SiloKitException $e) {
                self::assertSame(ErrorCode::ValidationFailed, $e->errorCode);
                self::assertStringNotContainsString(\is_string($bad['value'] ?? null) && \strlen($bad['value']) > 1 ? $bad['value'] : '@@', $e->getMessage());
            }
        }
        $this->authorizer->deny = ['CONFIGURE'];
        try {
            $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'x', 'reason' => 'x'], self::key());
            self::fail('stored without CONFIGURE');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::PolicyDenied, $e->errorCode);
        }
        self::assertSame([], $this->records->secrets);
        $this->authorizer->deny = ['READ'];
        $this->expectException(SiloKitException::class);
        $this->sealed->status($this->app, 'vault://storage/aws');
    }

    public function testATamperedSecretOrARetiredMasterKeyRevealsNothing(): void
    {
        $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'v', 'reason' => 'x'], self::key());
        $this->sealed->set($this->app, ['ref' => 'vault://storage/gcs', 'value' => 'g', 'reason' => 'x'], self::key());
        $row = &$this->records->secrets['SILO-SHOP']['vault://storage/aws'];
        $row['sealed'][30] = $row['sealed'][30] === 'a' ? 'b' : 'a';
        unset($row);
        self::assertNull($this->sealed->find('vault://storage/aws', $this->app));

        // A sealed value moved to another reference does not open: it is bound to its reference.
        $this->records->secrets['SILO-SHOP']['vault://storage/moved'] = ['ref' => 'vault://storage/moved'] + $this->records->secrets['SILO-SHOP']['vault://storage/gcs'];
        self::assertNull($this->sealed->find('vault://storage/moved', $this->app));

        $rotated = $this->sealed(['k1' => self::MASTER, 'k2' => str_repeat('n', 32)], 'k2');
        self::assertSame('g', $rotated->find('vault://storage/gcs', $this->app), 'an earlier master still opens what it sealed');
        $rotated->set($this->app, ['ref' => 'vault://storage/new', 'value' => 'n', 'reason' => 'x'], self::key());
        self::assertSame('k2', $this->records->secrets['SILO-SHOP']['vault://storage/new']['key_id']);
        self::assertNull($this->sealed(['k3' => str_repeat('m', 32)], 'k3')->find('vault://storage/gcs', $this->app), 'retired master');
    }

    public function testAModuleRevealsOnlyUnderItsDeclaredPrefixesFromTheFirstSourceThatHasIt(): void
    {
        $this->sealed->set($this->app, ['ref' => 'vault://storage/aws', 'value' => 'from-sealed', 'reason' => 'x'], self::key());
        $env = new EnvironmentSecrets(['vault://storage/aws' => 'STORAGE_AWS', 'vault://storage/gcs' => 'STORAGE_GCS', 'vault://payments/key' => 'PAY_KEY'],
            static fn (string $var): ?string => ['STORAGE_AWS' => 'from-env', 'STORAGE_GCS' => 'gcs-from-env', 'PAY_KEY' => 'pay'][$var] ?? null);
        $storage = new ScopedSecrets(['vault://storage'], [$this->sealed, $env]);

        self::assertSame('from-sealed', $storage->reveal('vault://storage/aws', $this->app), 'sealed first');
        self::assertSame('from-env', $storage->reveal('vault://storage/aws'), 'no Silo: deployment-wide sources only');
        self::assertSame('gcs-from-env', $storage->reveal('vault://storage/gcs', $this->app));
        self::assertNull($storage->reveal('vault://storage/none', $this->app));
        foreach (['vault://payments/key', 'vault://storage-old/aws', 'vault://storage/../payments/key'] as $ref) {
            try {
                $storage->reveal($ref, $this->app);
                self::fail("revealed {$ref}");
            } catch (SiloKitException $e) {
                self::assertContains($e->errorCode, [ErrorCode::PolicyDenied, ErrorCode::ValidationFailed], $ref);
            }
        }
        $envFirst = new ScopedSecrets(['vault://storage'], [$env, $this->sealed]);
        self::assertSame('from-env', $envFirst->reveal('vault://storage/aws', $this->app), 'the configured order decides');
    }

    public function testTheKeyDirectoryStaysInsideItsDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/silokit-keys-' . bin2hex(random_bytes(4));
        mkdir($dir . '/storage', 0700, true);
        file_put_contents($dir . '/storage/aws', "dir-secret\n");
        file_put_contents($dir . '/outside', 'nope');
        try {
            $keys = new KeyDirectorySecrets($dir);
            self::assertSame('dir-secret', $keys->find('vault://storage/aws', null), 'a trailing newline is trimmed');
            self::assertNull($keys->find('vault://storage/none', null));
            self::assertNull($keys->find('vault://storage/../outside', null));
            self::assertNull($keys->find('vault://storage/.hidden', null));
            self::assertSame('dir-secret', (new ScopedSecrets(['vault://storage'], [$keys]))->reveal('vault://storage/aws'));
        } finally {
            @unlink($dir . '/storage/aws');
            @unlink($dir . '/outside');
            @rmdir($dir . '/storage');
            @rmdir($dir);
        }
    }

    public function testWeakMasterKeysAndBadSourcesAreRefused(): void
    {
        foreach ([[['k1' => 'short'], 'k1'], [['k1' => self::MASTER], 'k2'], [['K 1' => self::MASTER], 'K 1']] as [$masters, $current]) {
            try {
                $this->sealed($masters, $current);
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new EnvironmentSecrets(['vault://storage/aws' => 'lower_case; rm']);
    }
}
