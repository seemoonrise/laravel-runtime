<?php

// Unit tests for EnvironmentMerge: a bundle only adds names. A name Moonrise or the platform always sets is refused,
// and so is a name already in the environment. Refusals name the variables, never a value.

namespace Moonrise\Runtime\Tests\Unit\Config;

use Moonrise\Runtime\Config\EnvironmentMerge;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Moonrise\Runtime\Config\VariableList;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EnvironmentMergeTest extends TestCase
{
    private const string CANARY = 'canary-91b7e2d4c6a8';

    #[Test]
    public function the_bundle_adds_its_variables_beside_the_existing_ones(): void
    {
        $merged = $this->merge()->merge(['PATH' => '/usr/bin', 'APP_ENV' => 'production'], ['MAIL_HOST' => 'smtp.example.com']);

        $this->assertSame(['PATH' => '/usr/bin', 'APP_ENV' => 'production', 'MAIL_HOST' => 'smtp.example.com'], $merged);
    }

    #[Test]
    public function a_name_moonrise_always_sets_is_refused_even_when_absent(): void
    {
        try {
            $this->merge()->merge(['PATH' => '/usr/bin'], ['APP_DEBUG' => self::CANARY, 'MOONRISE_RELEASE' => self::CANARY]);
            $this->fail('Expected the reserved names to be refused.');
        } catch (ConfigLoadFailed $exception) {
            $this->assertStringContainsString('APP_DEBUG, MOONRISE_RELEASE', $exception->getMessage());
            $this->assertStringNotContainsString(self::CANARY, $exception->getMessage());
        }
    }

    #[Test]
    public function a_bundle_setting_sqs_suffix_is_refused_because_it_would_rename_every_sqs_queue(): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('SQS_SUFFIX');

        $this->merge()->merge(['PATH' => '/usr/bin'], ['SQS_SUFFIX' => '-staging']);
    }

    #[Test]
    public function a_name_already_in_the_environment_is_never_overwritten(): void
    {
        try {
            $this->merge()->merge(['DB_HOST' => 'managed.example.com'], ['DB_HOST' => self::CANARY]);
            $this->fail('Expected the collision to be refused.');
        } catch (ConfigLoadFailed $exception) {
            $this->assertStringContainsString('DB_HOST', $exception->getMessage());
            $this->assertStringNotContainsString(self::CANARY, $exception->getMessage());
            $this->assertStringNotContainsString('managed.example.com', $exception->getMessage());
        }
    }

    #[Test]
    public function managed_names_and_the_app_key_are_the_apps_when_moonrise_did_not_set_them(): void
    {
        $merged = $this->merge()->merge(['PATH' => '/usr/bin'], ['DB_HOST' => 'attached.example.com', 'APP_KEY' => 'base64:abc']);

        $this->assertSame('attached.example.com', $merged['DB_HOST']);
        $this->assertSame('base64:abc', $merged['APP_KEY']);
    }

    /**
     * R42-RD-4: the app's REDIS_CLIENT reaches the process when it is one of the two Laravel knows, and the compiler
     * left its own out (as for APP_KEY).
     */
    #[Test]
    #[TestWith(['phpredis'])]
    #[TestWith(['predis'])]
    public function a_redis_client_laravel_knows_is_let_through(string $client): void
    {
        $merged = $this->merge()->merge(['PATH' => '/usr/bin', 'REDIS_URL' => 'tls://cache.example.com:6379'], ['REDIS_CLIENT' => $client]);

        $this->assertSame($client, $merged['REDIS_CLIENT']);
    }

    /**
     * The cache is managed when the process environment (never the bundle) already holds another name of the same
     * category, here REDIS_URL, which the compiler writes only for a cache Moonrise manages.
     */
    #[Test]
    #[TestWith(['relay'])]
    #[TestWith(['PHPREDIS'])]
    #[TestWith([''])]
    public function a_redis_client_laravel_would_reject_is_refused_while_moonrise_manages_the_cache(string $client): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('REDIS_CLIENT');

        $this->merge()->merge(['PATH' => '/usr/bin', 'REDIS_URL' => 'tls://cache.example.com:6379'], ['REDIS_CLIENT' => $client]);
    }

    /**
     * The case this closes: a custom client saved while the cache was not managed (the save accepts any value then),
     * and the cache becomes managed afterwards.
     */
    #[Test]
    public function a_custom_client_saved_before_the_cache_became_managed_stops_the_start_once_it_is(): void
    {
        $saved = ['REDIS_CLIENT' => 'custom'];

        $this->assertSame('custom', $this->merge()->merge(['PATH' => '/usr/bin'], $saved)['REDIS_CLIENT']);

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('REDIS_CLIENT may only be predis or phpredis');

        $this->merge()->merge(['PATH' => '/usr/bin', 'CACHE_STORE' => 'redis'], $saved);
    }

    #[Test]
    #[TestWith(['relay'])]
    #[TestWith(['custom'])]
    #[TestWith([''])]
    public function any_value_passes_untouched_while_the_cache_is_not_managed(string $client): void
    {
        $merged = $this->merge()->merge(['PATH' => '/usr/bin', 'DB_HOST' => 'managed.example.com'], ['REDIS_CLIENT' => $client]);

        $this->assertSame($client, $merged['REDIS_CLIENT']);
    }

    #[Test]
    public function the_bundle_alone_never_says_the_cache_is_managed(): void
    {
        $merged = $this->merge()->merge(['PATH' => '/usr/bin'], ['REDIS_CLIENT' => 'custom', 'REDIS_URL' => 'tls://attached.example.com:6379']);

        $this->assertSame('custom', $merged['REDIS_CLIENT']);
    }

    #[Test]
    public function the_refusal_names_the_two_it_may_be_and_never_the_value(): void
    {
        try {
            $this->merge()->merge(['PATH' => '/usr/bin', 'REDIS_URL' => 'tls://cache.example.com:6379'], ['REDIS_CLIENT' => self::CANARY]);
            $this->fail('Expected the client name to be refused.');
        } catch (ConfigLoadFailed $exception) {
            $this->assertStringContainsString('REDIS_CLIENT may only be predis or phpredis', $exception->getMessage());
            $this->assertStringNotContainsString(self::CANARY, $exception->getMessage());
        }
    }

    /**
     * R-4: the compiler leaves its own REDIS_CLIENT out once the app chose one, so the process environment holds the
     * cache's other names and the bundle brings the client: it is set once, and nothing is overwritten.
     */
    #[Test]
    public function the_apps_client_and_a_managed_caches_other_names_meet_in_the_process_once(): void
    {
        $compiled = ['PATH' => '/usr/bin', 'REDIS_URL' => 'tls://cache.example.com:6379', 'CACHE_STORE' => 'redis', 'SESSION_DRIVER' => 'redis'];

        $merged = $this->merge()->merge($compiled, ['REDIS_CLIENT' => 'phpredis']);

        $this->assertSame('phpredis', $merged['REDIS_CLIENT']);
        $this->assertSame(count($compiled) + 1, count($merged));
    }

    #[Test]
    public function a_redis_client_the_environment_already_sets_is_still_never_overwritten(): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('REDIS_CLIENT');
        $this->expectExceptionMessage('already sets');

        $this->merge()->merge(['REDIS_CLIENT' => 'predis'], ['REDIS_CLIENT' => 'phpredis']);
    }

    #[Test]
    public function the_names_it_refuses_today_are_still_refused_beside_a_good_redis_client(): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('APP_DEBUG');

        $this->merge()->merge(['PATH' => '/usr/bin', 'REDIS_URL' => 'tls://cache.example.com:6379'], ['REDIS_CLIENT' => 'phpredis', 'APP_DEBUG' => 'true']);
    }

    private function merge(): EnvironmentMerge
    {
        return new EnvironmentMerge(VariableList::shared());
    }
}
