<?php

// Unit tests for reading M6-D1's named bindings from the environment: MOONRISE_DATABASE_{KEY}_*, MOONRISE_CACHE_{KEY}_*
// and MOONRISE_BUCKET_{KEY}, where {KEY} is the resource's key upper-cased with "-" as "_" (keys hold no "_", so
// the name comes back exactly). A binding missing a part, or naming an engine Moonrise does not run, is refused. The
// default store's pointers (MOONRISE_DATABASE_DEFAULT, MOONRISE_CACHE_DEFAULT) read DB_* and REDIS_* as that binding,
// and one that cannot bind adds nothing and a note.

namespace Moonrise\Runtime\Tests\Unit\Resources;

use Moonrise\Runtime\Resources\Exceptions\UnusableResourceBinding;
use Moonrise\Runtime\Resources\ResourceBindings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ResourceBindingsTest extends TestCase
{
    /** The conventional variables, holding what database() binds. */
    private const array DB = ['DB_CONNECTION' => 'mysql', 'DB_HOST' => 'db.internal', 'DB_PORT' => '3306', 'DB_DATABASE' => 'app', 'DB_USERNAME' => 'app_a', 'DB_PASSWORD' => 'pw'];

    #[Test]
    public function each_kind_is_read_under_its_resources_key(): void
    {
        $bindings = ResourceBindings::fromEnvironment([
            ...$this->database('ANALYTICS_EU', 'pgsql'),
            'MOONRISE_CACHE_LOCKS_URL' => 'tls://locks.cache.amazonaws.com:6379',
            'MOONRISE_CACHE_LOCKS_PASSWORD' => 'token',
            'MOONRISE_BUCKET_EXPORTS' => 'moonrise-t-exports--123456789012-us-east-2-an',
            'MOONRISE_RELEASE' => '42',
            'PATH' => '/usr/bin',
        ]);

        $this->assertSame(['analytics-eu' => ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => '5432', 'database' => 'app', 'username' => 'app_a', 'password' => 'pw']], $bindings->databases);
        $this->assertSame(['locks' => ['url' => 'tls://locks.cache.amazonaws.com:6379', 'password' => 'token']], $bindings->caches);
        $this->assertSame(['exports' => 'moonrise-t-exports--123456789012-us-east-2-an'], $bindings->buckets);
    }

    #[Test]
    public function a_key_that_ends_like_a_field_still_reads_back_exactly(): void
    {
        $bindings = ResourceBindings::fromEnvironment($this->database('PRIMARY_HOST', 'mysql'));

        $this->assertSame(['primary-host'], array_keys($bindings->databases));
    }

    #[Test]
    public function a_cache_without_a_token_has_no_password(): void
    {
        $bindings = ResourceBindings::fromEnvironment(['MOONRISE_CACHE_SESSIONS_URL' => 'tls://sessions.cache.amazonaws.com:6379']);

        $this->assertSame(['sessions' => ['url' => 'tls://sessions.cache.amazonaws.com:6379', 'password' => null]], $bindings->caches);
    }

    #[Test]
    #[TestWith(['MOONRISE_DATABASE_REPORTS_HOST', 'MOONRISE_DATABASE_REPORTS_HOST'])]
    #[TestWith(['MOONRISE_DATABASE_REPORTS_PASSWORD', 'MOONRISE_DATABASE_REPORTS_PASSWORD'])]
    #[TestWith(['MOONRISE_DATABASE_REPORTS_PORT', 'MOONRISE_DATABASE_REPORTS_PORT'])]
    public function a_database_binding_missing_a_part_is_refused(string $removed, string $named): void
    {
        $environment = $this->database('REPORTS', 'mysql');
        unset($environment[$removed]);

        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage($named);

        ResourceBindings::fromEnvironment($environment);
    }

    #[Test]
    public function an_empty_part_counts_as_missing(): void
    {
        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage('MOONRISE_DATABASE_REPORTS_HOST');

        ResourceBindings::fromEnvironment([...$this->database('REPORTS', 'mysql'), 'MOONRISE_DATABASE_REPORTS_HOST' => '']);
    }

    #[Test]
    public function a_cache_token_without_its_url_is_refused(): void
    {
        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage('MOONRISE_CACHE_LOCKS_URL');

        ResourceBindings::fromEnvironment(['MOONRISE_CACHE_LOCKS_PASSWORD' => 'token']);
    }

    #[Test]
    public function an_engine_moonrise_does_not_run_is_refused(): void
    {
        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage('mysql or pgsql');

        ResourceBindings::fromEnvironment($this->database('REPORTS', 'sqlsrv'));
    }

    #[Test]
    public function an_empty_bucket_name_is_refused(): void
    {
        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage('MOONRISE_BUCKET_EXPORTS');

        ResourceBindings::fromEnvironment(['MOONRISE_BUCKET_EXPORTS' => '']);
    }

    #[Test]
    public function a_default_database_pointer_reads_db_variables_as_its_binding(): void
    {
        $pointer = ResourceBindings::fromEnvironment([...self::DB, 'MOONRISE_DATABASE_DEFAULT' => 'database']);
        $binding = ResourceBindings::fromEnvironment($this->database('DATABASE', 'mysql'));

        $this->assertSame($binding->databases, $pointer->databases);
        $this->assertSame([], $pointer->notes);
    }

    #[Test]
    public function a_default_cache_pointer_reads_redis_url_and_its_password_when_set(): void
    {
        $this->assertSame(['cache' => ['url' => 'tls://cache.internal:6379', 'password' => null]], ResourceBindings::fromEnvironment(['MOONRISE_CACHE_DEFAULT' => 'cache', 'REDIS_URL' => 'tls://cache.internal:6379'])->caches);
        $this->assertSame(
            ResourceBindings::fromEnvironment(['MOONRISE_CACHE_CACHE_URL' => 'tls://cache.internal:6379', 'MOONRISE_CACHE_CACHE_PASSWORD' => 'token'])->caches,
            ResourceBindings::fromEnvironment(['MOONRISE_CACHE_DEFAULT' => 'cache', 'REDIS_URL' => 'tls://cache.internal:6379', 'REDIS_PASSWORD' => 'token'])->caches,
        );
    }

    #[Test]
    public function a_full_binding_wins_over_a_pointer_to_the_same_key_and_says_so(): void
    {
        $bindings = ResourceBindings::fromEnvironment([...$this->database('DATABASE', 'pgsql'), ...self::DB, 'MOONRISE_DATABASE_DEFAULT' => 'database']);

        $this->assertSame('pgsql', $bindings->databases['database']['driver']);
        $this->assertSame([['kind' => 'database', 'key' => 'database', 'outcome' => 'full binding wins', 'missing' => null]], $bindings->notes);
    }

    #[Test]
    public function a_pointer_whose_values_are_missing_registers_nothing_and_says_which(): void
    {
        $bindings = ResourceBindings::fromEnvironment([...array_diff_key(self::DB, ['DB_PASSWORD' => true, 'DB_HOST' => true]), 'MOONRISE_DATABASE_DEFAULT' => 'database', 'MOONRISE_CACHE_DEFAULT' => 'cache']);

        $this->assertSame([[], []], [$bindings->databases, $bindings->caches]);
        $this->assertSame([
            ['kind' => 'database', 'key' => 'database', 'outcome' => 'values missing', 'missing' => 'DB_HOST,DB_PASSWORD'],
            ['kind' => 'cache', 'key' => 'cache', 'outcome' => 'values missing', 'missing' => 'REDIS_URL'],
        ], $bindings->notes);
    }

    #[Test]
    #[TestWith(['sqlite', 'unknown driver'])]
    #[TestWith(['', 'values missing'])]
    public function a_pointer_to_an_engine_moonrise_does_not_run_registers_nothing(string $driver, string $outcome): void
    {
        $bindings = ResourceBindings::fromEnvironment([...self::DB, 'DB_CONNECTION' => $driver, 'MOONRISE_DATABASE_DEFAULT' => 'database']);

        $this->assertSame([], $bindings->databases);
        $this->assertSame($outcome, $bindings->notes[0]['outcome']);
    }

    #[Test]
    #[TestWith(['Data base'])]
    #[TestWith(['DATABASE'])]
    #[TestWith(['a_b'])]
    #[TestWith(['1db'])]
    #[TestWith(['db-'])]
    #[TestWith(['a--b'])]
    public function a_pointer_that_names_no_key_registers_nothing(string $key): void
    {
        $bindings = ResourceBindings::fromEnvironment([...self::DB, 'MOONRISE_DATABASE_DEFAULT' => $key]);

        $this->assertSame([], $bindings->databases);
        $this->assertSame([['kind' => 'database', 'key' => null, 'outcome' => 'not a key', 'missing' => null]], $bindings->notes);
    }

    #[Test]
    public function db_and_redis_variables_without_a_pointer_bind_nothing(): void
    {
        $bindings = ResourceBindings::fromEnvironment([...self::DB, 'REDIS_URL' => 'tls://cache.internal:6379']);

        $this->assertTrue($bindings->isEmpty());
        $this->assertSame([], $bindings->notes);
    }

    #[Test]
    public function no_variables_means_no_bindings(): void
    {
        $bindings = ResourceBindings::fromEnvironment(['MOONRISE_RELEASE' => '42']);

        $this->assertSame([[], [], []], [$bindings->databases, $bindings->caches, $bindings->buckets]);
        $this->assertTrue($bindings->isEmpty());
    }

    /** @return array<string, string> */
    private function database(string $key, string $driver): array
    {
        return [
            "MOONRISE_DATABASE_{$key}_DRIVER" => $driver,
            "MOONRISE_DATABASE_{$key}_HOST" => 'db.internal',
            "MOONRISE_DATABASE_{$key}_PORT" => $driver === 'pgsql' ? '5432' : '3306',
            "MOONRISE_DATABASE_{$key}_DATABASE" => 'app',
            "MOONRISE_DATABASE_{$key}_USERNAME" => 'app_a',
            "MOONRISE_DATABASE_{$key}_PASSWORD" => 'pw',
        ];
    }
}
