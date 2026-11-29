<?php

// Feature tests for M6-D1's named bindings: the database connections, Redis connections and S3 disks the runtime
// registers from MOONRISE_DATABASE_{KEY}_*, MOONRISE_CACHE_{KEY}_* and MOONRISE_BUCKET_{KEY}, and from the default
// store's pointers (MOONRISE_DATABASE_DEFAULT and MOONRISE_CACHE_DEFAULT over DB_* and REDIS_*), so DB::connection('reports'),
// Redis::connection('locks') and Storage::disk('exports') work without a config edit. An app's own entry always wins,
// Laravel's own structural Redis keys are never written, a partial binding stops the app at boot, and nothing is
// registered without the variables. Each test boots the app with its variables already in the environment and its
// config already loaded, as a real process starts.

namespace Moonrise\Runtime\Tests\Feature\Resources;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Resources\Exceptions\UnusableResourceBinding;
use Moonrise\Runtime\Tests\Support\Resources\FailsWhileBooting;
use Moonrise\Runtime\Tests\Support\Resources\PasswordedRedis;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class NamedBindingsTest extends TestCase
{
    use SetsEnvironment;

    private const array REPORTS = [
        'MOONRISE_DATABASE_REPORTS_DRIVER' => 'mysql',
        'MOONRISE_DATABASE_REPORTS_HOST' => 'reports.cluster-abc.us-east-2.rds.amazonaws.com',
        'MOONRISE_DATABASE_REPORTS_PORT' => '3306',
        'MOONRISE_DATABASE_REPORTS_DATABASE' => 'reports',
        'MOONRISE_DATABASE_REPORTS_USERNAME' => 'app_a',
        'MOONRISE_DATABASE_REPORTS_PASSWORD' => 'reports-password',
    ];

    /** The default store's values under the conventional names, as the compiler writes them beside a pointer. */
    private const array DEFAULT_DB = [
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'default.cluster-abc.us-east-2.rds.amazonaws.com',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'app',
        'DB_USERNAME' => 'app_a',
        'DB_PASSWORD' => 'default-password',
    ];

    private const string EXPORTS = 'moonrise-t-exports--123456789012-us-east-2-an';

    /** @var resource */
    private mixed $log;

    /** @var array<string, mixed> config the app's own files hold */
    private array $appConfig = [];

    private ?PasswordedRedis $redis = null;

    protected function setUp(): void
    {
        $this->log = fopen('php://memory', 'w+');

        parent::setUp();
    }

    /** @var list<class-string> providers the app registers after Moonrise's */
    private array $appProviders = [];

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ...$this->appProviders];
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        // Before any provider registers, so the runtime's register()-time lines land here.
        $app->instance(LogLine::class, new LogLine($this->log));
        $app['config']->set([
            'moonrise.aws.region' => 'us-east-2',
            'database.redis.client' => 'phpredis',
            'database.redis.options' => ['prefix' => 'moonrise-test:'],
            ...$this->appConfig,
        ]);
    }

    protected function tearDown(): void
    {
        $this->redis?->stop();
        $this->restoreEnvironment();

        parent::tearDown();
    }

    #[Test]
    public function a_named_database_connection_resolves_from_its_variables(): void
    {
        $this->bootWith(self::REPORTS);

        $reports = DB::connection('reports');

        $this->assertInstanceOf(MySqlConnection::class, $reports);
        $this->assertSame('reports.cluster-abc.us-east-2.rds.amazonaws.com', $reports->getConfig('host'));
        $this->assertSame('3306', (string) $reports->getConfig('port'));
        $this->assertSame('reports', $reports->getConfig('database'));
        $this->assertSame('app_a', $reports->getConfig('username'));
        $this->assertSame('reports-password', $reports->getConfig('password'));
        $this->assertNull($reports->getConfig('url'));
    }

    #[Test]
    public function a_postgres_binding_takes_the_pgsql_driver(): void
    {
        $this->bootWith([
            'MOONRISE_DATABASE_ANALYTICS_EU_DRIVER' => 'pgsql',
            'MOONRISE_DATABASE_ANALYTICS_EU_HOST' => 'analytics.internal',
            'MOONRISE_DATABASE_ANALYTICS_EU_PORT' => '5432',
            'MOONRISE_DATABASE_ANALYTICS_EU_DATABASE' => 'analytics',
            'MOONRISE_DATABASE_ANALYTICS_EU_USERNAME' => 'app_b',
            'MOONRISE_DATABASE_ANALYTICS_EU_PASSWORD' => 'analytics-password',
        ]);

        $analytics = DB::connection('analytics-eu');

        $this->assertInstanceOf(PostgresConnection::class, $analytics);
        $this->assertSame('analytics.internal', $analytics->getConfig('host'));
        $this->assertSame('5432', (string) $analytics->getConfig('port'));
    }

    #[Test]
    public function the_default_connections_address_never_reaches_a_binding(): void
    {
        $this->bootWith(self::REPORTS, ['database.connections.mysql.url' => 'mysql://app:default-password@default.internal/app', 'database.connections.mysql.unix_socket' => '/var/run/mysqld.sock']);

        $this->assertNull(DB::connection('reports')->getConfig('url'));
        $this->assertNull(DB::connection('reports')->getConfig('unix_socket'));
        $this->assertSame('reports.cluster-abc.us-east-2.rds.amazonaws.com', DB::connection('reports')->getConfig('host'));
    }

    /** "Make default": the compiler points DB_* at reports and keeps writing its named binding. */
    #[Test]
    public function a_binding_still_resolves_after_its_resource_becomes_the_default(): void
    {
        $this->bootWith(self::REPORTS, ['database.connections.mysql.host' => self::REPORTS['MOONRISE_DATABASE_REPORTS_HOST']]);

        $this->assertSame('reports.cluster-abc.us-east-2.rds.amazonaws.com', DB::connection('reports')->getConfig('host'));
        $this->assertSame('reports.cluster-abc.us-east-2.rds.amazonaws.com', DB::connection('mysql')->getConfig('host'));
    }

    #[Test]
    public function an_app_defined_connection_is_untouched(): void
    {
        $this->bootWith(self::REPORTS, ['database.connections.reports' => ['driver' => 'sqlite', 'database' => ':memory:']]);

        $this->assertSame(['driver' => 'sqlite', 'database' => ':memory:'], config('database.connections.reports'));
    }

    #[Test]
    public function a_named_redis_connection_carries_its_password(): void
    {
        if (PasswordedRedis::binary() === null || ! class_exists(\Redis::class)) {
            $this->markTestSkipped('redis-server and phpredis are needed for the password round trip.');
        }

        $this->redis = PasswordedRedis::start('locks-token');
        $this->bootWith(['MOONRISE_CACHE_LOCKS_URL' => $this->redis->url(), 'MOONRISE_CACHE_LOCKS_PASSWORD' => 'locks-token']);

        Redis::connection('locks')->set('probe', 'held');

        $this->assertSame('held', Redis::connection('locks')->get('probe'));
        $this->assertSame('locks-token', config('database.redis.locks.password'));
    }

    #[Test]
    public function a_cache_created_before_tokens_binds_without_a_password(): void
    {
        $this->bootWith(['MOONRISE_CACHE_SESSIONS_URL' => 'tls://sessions.cache.amazonaws.com:6379']);

        $this->assertSame('tls://sessions.cache.amazonaws.com:6379', config('database.redis.sessions.url'));
        $this->assertNull(config('database.redis.sessions.password'));
    }

    #[Test]
    public function laravels_own_redis_keys_are_never_written(): void
    {
        $this->bootWith([
            'MOONRISE_CACHE_CLIENT_URL' => 'tls://a.cache.amazonaws.com:6379',
            'MOONRISE_CACHE_OPTIONS_URL' => 'tls://b.cache.amazonaws.com:6379',
            'MOONRISE_CACHE_CLUSTERS_URL' => 'tls://c.cache.amazonaws.com:6379',
        ]);

        $this->assertSame('phpredis', config('database.redis.client'));
        $this->assertSame(['prefix' => 'moonrise-test:'], config('database.redis.options'));
        $this->assertNull(config('database.redis.clusters'));
    }

    #[Test]
    public function a_named_disk_resolves_to_its_bucket(): void
    {
        $this->bootWith(['MOONRISE_BUCKET_EXPORTS' => self::EXPORTS]);

        $this->assertInstanceOf(AwsS3V3Adapter::class, Storage::disk('exports'));
        $this->assertSame(self::EXPORTS, config('filesystems.disks.exports.bucket'));
        $this->assertSame('us-east-2', config('filesystems.disks.exports.region'));
        $this->assertArrayNotHasKey('key', config('filesystems.disks.exports'));
    }

    #[Test]
    public function an_app_defined_disk_is_untouched(): void
    {
        $this->bootWith(['MOONRISE_BUCKET_EXPORTS' => self::EXPORTS], ['filesystems.disks.exports' => ['driver' => 'local', 'root' => '/tmp/exports']]);

        $this->assertSame(['driver' => 'local', 'root' => '/tmp/exports'], config('filesystems.disks.exports'));
    }

    #[Test]
    public function a_partial_database_binding_stops_the_app_at_boot(): void
    {
        $this->expectException(UnusableResourceBinding::class);
        $this->expectExceptionMessage('MOONRISE_DATABASE_REPORTS_PASSWORD');

        $this->bootWith(['MOONRISE_DATABASE_REPORTS_DRIVER' => 'mysql', 'MOONRISE_DATABASE_REPORTS_HOST' => 'reports.internal']);
    }

    #[Test]
    public function nothing_is_registered_without_the_variables(): void
    {
        $this->assertNull(config('database.connections.reports'));
        $this->assertNull(config('database.redis.locks'));
        $this->assertNull(config('filesystems.disks.exports'));
    }

    /** M6-D1 option (b): the default store's pointer builds exactly what a full binding with the same values builds. */
    #[Test]
    public function a_database_pointer_builds_the_same_connection_as_a_full_binding(): void
    {
        $this->bootWith([...self::DEFAULT_DB, 'MOONRISE_DATABASE_DEFAULT' => 'database']);
        $fromPointer = config('database.connections.database');

        $this->bootWith([...self::DEFAULT_DB, ...self::bindingOf('DATABASE', self::DEFAULT_DB)]);
        $fromBinding = config('database.connections.database');

        $this->assertIsArray($fromPointer);
        $this->assertSame($fromBinding, $fromPointer);
        $this->assertSame('default.cluster-abc.us-east-2.rds.amazonaws.com', DB::connection('database')->getConfig('host'));
        $this->assertNull($fromPointer['url']);
    }

    #[Test]
    public function a_cache_pointer_builds_the_same_connection_as_a_full_binding(): void
    {
        $this->bootWith(['REDIS_URL' => 'tls://default.cache.amazonaws.com:6379', 'MOONRISE_CACHE_DEFAULT' => 'sessions']);
        $fromPointer = config('database.redis.sessions');

        $this->bootWith(['REDIS_URL' => 'tls://default.cache.amazonaws.com:6379', 'MOONRISE_CACHE_SESSIONS_URL' => 'tls://default.cache.amazonaws.com:6379']);
        $fromBinding = config('database.redis.sessions');

        $this->assertIsArray($fromPointer);
        $this->assertSame('tls://default.cache.amazonaws.com:6379', $fromPointer['url']);
        $this->assertSame($fromBinding, $fromPointer);

        // Laravel's own config defines database.redis.cache: a pointer to it leaves the app's entry, as a binding does.
        $this->bootWith(['REDIS_URL' => 'tls://default.cache.amazonaws.com:6379', 'MOONRISE_CACHE_DEFAULT' => 'cache'], ['database.redis.cache' => ['url' => 'tls://the-apps-own:6379']]);
        $this->assertSame(['url' => 'tls://the-apps-own:6379'], config('database.redis.cache'));
    }

    #[Test]
    public function an_app_defined_connection_wins_over_a_pointer_as_over_a_binding(): void
    {
        $this->bootWith([...self::DEFAULT_DB, 'MOONRISE_DATABASE_DEFAULT' => 'database'], ['database.connections.database' => ['driver' => 'sqlite', 'database' => ':memory:']]);

        $this->assertSame(['driver' => 'sqlite', 'database' => ':memory:'], config('database.connections.database'));
    }

    #[Test]
    public function a_full_binding_and_a_pointer_to_one_key_take_the_binding_and_log_one_line(): void
    {
        $this->bootWith([...self::DEFAULT_DB, ...self::REPORTS, 'MOONRISE_DATABASE_DEFAULT' => 'reports']);

        $this->assertSame('reports.cluster-abc.us-east-2.rds.amazonaws.com', config('database.connections.reports.host'));
        $this->assertSame([['moonrise' => 'resource-default-pointer', 'kind' => 'database', 'key' => 'reports', 'outcome' => 'full binding wins', 'missing' => null]], $this->logLines());
    }

    #[Test]
    public function a_pointer_whose_values_are_missing_registers_nothing_logs_why_and_never_stops_the_app(): void
    {
        $this->bootWith([...array_diff_key(self::DEFAULT_DB, ['DB_PASSWORD' => true]), 'MOONRISE_DATABASE_DEFAULT' => 'database']);

        $this->assertNull(config('database.connections.database'));
        $this->assertSame([['moonrise' => 'resource-default-pointer', 'kind' => 'database', 'key' => 'database', 'outcome' => 'values missing', 'missing' => 'DB_PASSWORD']], $this->logLines());
        $this->assertStringNotContainsString(self::DEFAULT_DB['DB_HOST'], (string) json_encode($this->logLines()), 'never a value');
    }

    #[Test]
    public function the_line_is_written_even_when_the_app_then_fails_to_boot(): void
    {
        $this->appProviders = [FailsWhileBooting::class];

        try {
            $this->bootWith([...array_diff_key(self::DEFAULT_DB, ['DB_PASSWORD' => true]), 'MOONRISE_DATABASE_DEFAULT' => 'database']);
            $this->fail('the app provider\'s failure is not swallowed');
        } catch (RuntimeException) {
        }

        $this->assertSame(['values missing'], array_column($this->logLines(), 'outcome'));
    }

    #[Test]
    public function a_postgres_pointer_builds_the_same_connection_as_a_full_binding(): void
    {
        $postgres = [...self::DEFAULT_DB, 'DB_CONNECTION' => 'pgsql', 'DB_PORT' => '5432'];
        $this->bootWith([...$postgres, 'MOONRISE_DATABASE_DEFAULT' => 'analytics']);
        $fromPointer = config('database.connections.analytics');

        $this->bootWith([...$postgres, ...self::bindingOf('ANALYTICS', $postgres)]);

        $this->assertSame('pgsql', $fromPointer['driver'] ?? null);
        $this->assertSame(config('database.connections.analytics'), $fromPointer);
    }

    #[Test]
    public function a_key_named_default_keeps_its_full_binding(): void
    {
        $this->bootWith([...self::DEFAULT_DB, ...self::bindingOf('DEFAULT', [...self::DEFAULT_DB, 'DB_HOST' => 'named-default.internal']), 'MOONRISE_DATABASE_DEFAULT' => 'default']);

        $this->assertSame('named-default.internal', config('database.connections.default.host'));
        $this->assertSame(['full binding wins'], array_column($this->logLines(), 'outcome'));
    }

    #[Test]
    public function a_cache_pointer_naming_a_structural_redis_key_registers_nothing_and_says_so(): void
    {
        $this->bootWith(['REDIS_URL' => 'tls://default.cache.amazonaws.com:6379', 'MOONRISE_CACHE_DEFAULT' => 'options']);

        $this->assertSame(['prefix' => 'moonrise-test:'], config('database.redis.options'));
        $this->assertSame([['moonrise' => 'resource-default-pointer', 'kind' => 'cache', 'key' => 'options', 'outcome' => 'reserved key', 'missing' => null]], $this->logLines());
    }

    #[Test]
    public function db_variables_without_a_pointer_register_nothing_new(): void
    {
        $this->bootWith(self::DEFAULT_DB);

        $this->assertNull(config('database.connections.database'));
        $this->assertSame([], $this->logLines());
    }

    /**
     * The full binding the compiler would write for this key, holding the same values as the DB_* given.
     *
     * @param  array<string, string>  $db
     * @return array<string, string>
     */
    private static function bindingOf(string $key, array $db): array
    {
        return [
            "MOONRISE_DATABASE_{$key}_DRIVER" => $db['DB_CONNECTION'],
            "MOONRISE_DATABASE_{$key}_HOST" => $db['DB_HOST'],
            "MOONRISE_DATABASE_{$key}_PORT" => $db['DB_PORT'],
            "MOONRISE_DATABASE_{$key}_DATABASE" => $db['DB_DATABASE'],
            "MOONRISE_DATABASE_{$key}_USERNAME" => $db['DB_USERNAME'],
            "MOONRISE_DATABASE_{$key}_PASSWORD" => $db['DB_PASSWORD'],
        ];
    }

    /** @return list<array<string, mixed>> the runtime's log lines, decoded */
    private function logLines(): array
    {
        rewind($this->log);

        return array_values(array_map(fn (string $line): array => (array) json_decode($line, true), array_filter(explode(PHP_EOL, (string) stream_get_contents($this->log)))));
    }

    /**
     * Starts the app again with these variables in the environment and this config in the app's own files.
     *
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $appConfig
     */
    private function bootWith(array $variables, array $appConfig = []): void
    {
        $this->restoreEnvironment();
        ftruncate($this->log, 0);
        rewind($this->log);
        $this->setEnvironmentVariables($variables);
        $this->appConfig = $appConfig;
        $this->refreshApplication();
    }
}
