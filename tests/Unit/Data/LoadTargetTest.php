<?php

// Unit tests for LoadTarget (R91), the database moonrise:data:load replaces, in the three shapes the compiler writes:
// one managed database (DB_* only, reached with --default through the app's default connection), two or more (the
// default pointer, reached with --default through the connection RegisterBindings made from DB_*), and a non-default
// named binding (reached without --default, as in R90). It refuses DB_* without --default, a driver that is not MySQL,
// a default connection whose host, port, database or username differ from DB_* (by its entry or its url), a read and
// write split, a socket, a pointer naming another database, and a key with its own binding claimed as the default.
// No MySQL server: connections are made, never connected.

namespace Moonrise\Runtime\Tests\Unit\Data;

use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use Moonrise\Runtime\Data\LoadTarget;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class LoadTargetTest extends TestCase
{
    use SetsEnvironment;

    /** What the compiler writes for the default database (AppEnvironment::database), with fake values. */
    private const array DEFAULT_DATABASE = [
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'moonrise-abc123-database.cluster.us-east-2.rds.amazonaws.com',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'moonrise_app',
        'DB_USERNAME' => 'moonrise_app_user',
        'DB_PASSWORD' => 'default-password-value',
    ];

    /** A non-default database's named binding (AppEnvironment::bindings). */
    private const array REPORTS_BINDING = [
        'MOONRISE_DATABASE_REPORTS_DRIVER' => 'mysql',
        'MOONRISE_DATABASE_REPORTS_HOST' => 'moonrise-abc123-reports.cluster.us-east-2.rds.amazonaws.com',
        'MOONRISE_DATABASE_REPORTS_PORT' => '3306',
        'MOONRISE_DATABASE_REPORTS_DATABASE' => 'moonrise_reports',
        'MOONRISE_DATABASE_REPORTS_USERNAME' => 'moonrise_reports_user',
        'MOONRISE_DATABASE_REPORTS_PASSWORD' => 'reports-password-value',
    ];

    /** Every name a test may set, cleared first so the shell's own never leak in. */
    private const array NAMES = ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'DB_SOCKET', LoadTarget::POINTER, ...self::REPORTS_NAMES];

    private const array REPORTS_NAMES = ['MOONRISE_DATABASE_REPORTS_DRIVER', 'MOONRISE_DATABASE_REPORTS_HOST', 'MOONRISE_DATABASE_REPORTS_PORT', 'MOONRISE_DATABASE_REPORTS_DATABASE', 'MOONRISE_DATABASE_REPORTS_USERNAME', 'MOONRISE_DATABASE_REPORTS_PASSWORD'];

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreEnvironment();
    }

    #[Test]
    public function one_database_with_default_is_reached_through_the_apps_default_connection(): void
    {
        $this->environment(self::DEFAULT_DATABASE);

        $target = $this->resolve('database', default: true);

        $this->assertSame(['mysql', 'moonrise_app'], [$target->connectionName, $target->database]);
        $this->assertSame(['moonrise-abc123-database.cluster.us-east-2.rds.amazonaws.com', 'moonrise_app_user'], [$target->connection->getConfig('host'), $target->connection->getConfig('username')]);
        $this->assertContains('default-password-value', $target->secrets);
    }

    #[Test]
    public function one_database_without_default_is_refused_as_r90_refused_it(): void
    {
        $this->environment(self::DEFAULT_DATABASE);

        $this->assertRefused('this workload has no binding for database', fn () => $this->resolve('database', default: false));
    }

    #[Test]
    public function the_pointer_with_default_is_reached_through_moonrises_own_connection_for_its_key(): void
    {
        $this->environment([...self::DEFAULT_DATABASE, LoadTarget::POINTER => 'database', ...self::REPORTS_BINDING]);
        config(['database.connections.mysql.host' => 'an-app-override.internal']);

        $target = $this->resolve('database', default: true);

        $this->assertSame(['database', 'moonrise_app'], [$target->connectionName, $target->database], 'the pointer\'s binding, whatever the app\'s own mysql entry says');
        $this->assertSame('moonrise-abc123-database.cluster.us-east-2.rds.amazonaws.com', $target->connection->getConfig('host'));
    }

    #[Test]
    public function a_named_binding_without_default_still_loads_as_in_r90(): void
    {
        $this->environment([...self::DEFAULT_DATABASE, LoadTarget::POINTER => 'database', ...self::REPORTS_BINDING]);

        $target = $this->resolve('reports', default: false);

        $this->assertSame(['reports', 'moonrise_reports'], [$target->connectionName, $target->database]);
        $this->assertContains('reports-password-value', $target->secrets);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function notTheDefault(): array
    {
        return [
            'a pointer naming another database' => [[...self::DEFAULT_DATABASE, LoadTarget::POINTER => 'database', ...self::REPORTS_BINDING], 'reports', 'reports is not this workload\'s default database: MOONRISE_DATABASE_DEFAULT names another'],
            'a key with its own binding and no pointer' => [[...self::DEFAULT_DATABASE, ...self::REPORTS_BINDING], 'reports', 'reports has its own binding, so it is not this workload\'s default database'],
            'a pointer whose key also has a full binding' => [[...self::DEFAULT_DATABASE, LoadTarget::POINTER => 'reports', ...self::REPORTS_BINDING], 'reports', 'reports has its own binding as well as MOONRISE_DATABASE_DEFAULT, so Moonrise cannot tell which it is'],
            'a pointer without the password' => [[...array_diff_key(self::DEFAULT_DATABASE, ['DB_PASSWORD' => true]), LoadTarget::POINTER => 'database'], 'database', 'this workload has no binding for database: DB_PASSWORD is not set'],
            'no pointer and no DB_* at all' => [[], 'database', 'this workload has no binding for database: DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD are not set'],
            'a resource that is not a key' => [self::DEFAULT_DATABASE, 'Data_Base', 'Data_Base is not a database key'],
        ];
    }

    /**
     * @param  array<string, string>  $environment
     */
    #[Test]
    #[DataProvider('notTheDefault')]
    public function a_database_it_cannot_prove_is_the_default_is_refused(array $environment, string $resource, string $reason): void
    {
        $this->environment($environment);

        $this->assertRefused($reason, fn () => $this->resolve($resource, default: true));
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function notMysql(): array
    {
        return [
            'pgsql, without the pointer' => ['pgsql', null, 'database is a pgsql database: Moonrise loads into MySQL only'],
            'pgsql, with the pointer' => ['pgsql', 'database', 'database is a pgsql database: Moonrise loads into MySQL only'],
            'sqlite, without the pointer' => ['sqlite', null, 'database is a sqlite database: Moonrise loads into MySQL only'],
        ];
    }

    #[Test]
    #[DataProvider('notMysql')]
    public function a_default_database_that_is_not_mysql_is_refused(string $driver, ?string $pointer, string $reason): void
    {
        $this->environment([...self::DEFAULT_DATABASE, 'DB_CONNECTION' => $driver, ...($pointer === null ? [] : [LoadTarget::POINTER => $pointer])]);

        $this->assertRefused($reason, fn () => $this->resolve('database', default: true));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function defaultConnectionsElsewhere(): array
    {
        return [
            'another host' => [['database.connections.mysql.host' => 'laravel-cloud-db.internal']],
            'another port' => [['database.connections.mysql.port' => '3307']],
            'another database' => [['database.connections.mysql.database' => 'production']],
            'another username' => [['database.connections.mysql.username' => 'root']],
            'a url reaching elsewhere' => [['database.connections.mysql.url' => 'mysql://user:secret@laravel-cloud-db.internal:3306/moonrise_app']],
            'a read and write split' => [['database.connections.mysql.read' => ['host' => ['replica.internal']], 'database.connections.mysql.write' => ['host' => ['moonrise-abc123-database.cluster.us-east-2.rds.amazonaws.com']]]],
            'a socket' => [['database.connections.mysql.unix_socket' => '/var/run/mysqld/mysqld.sock']],
            'a url whose query names a socket' => [['database.connections.mysql.url' => 'mysql://moonrise_app_user:secret@moonrise-abc123-database.cluster.us-east-2.rds.amazonaws.com:3306/moonrise_app?unix_socket=/var/run/mysqld/mysqld.sock']],
            'a default connection that is not mysql' => [['database.default' => 'sqlite']],
            'a default connection with no entry' => [['database.default' => 'nowhere']],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[DataProvider('defaultConnectionsElsewhere')]
    public function a_default_connection_that_does_not_reach_exactly_db_star_is_refused(array $config): void
    {
        $this->environment(self::DEFAULT_DATABASE);
        config($config);
        $name = (string) config('database.default');

        $this->assertRefused("database.connections.{$name}, the app's default connection, is not one MySQL connection to DB_HOST, DB_PORT, DB_DATABASE and DB_USERNAME", fn () => $this->resolve('database', default: true));
    }

    #[Test]
    public function an_apps_own_entry_named_like_the_pointer_and_reaching_elsewhere_is_refused(): void
    {
        $this->environment([...self::DEFAULT_DATABASE, LoadTarget::POINTER => 'database']);
        config(['database.connections.database.host' => 'laravel-cloud-db.internal']);

        $this->assertRefused('database.connections.database is the app\'s own entry, not Moonrise\'s binding for database', fn () => $this->resolve('database', default: true));
    }

    #[Test]
    public function no_refusal_holds_a_value(): void
    {
        $this->environment(self::DEFAULT_DATABASE);
        config(['database.connections.mysql.host' => 'laravel-cloud-db.internal']);

        try {
            $this->resolve('database', default: true);
            $this->fail('expected a refusal');
        } catch (DataLoadRefused $refused) {
            foreach ([...array_values(self::DEFAULT_DATABASE), 'laravel-cloud-db.internal'] as $value) {
                if ($value !== 'mysql') {
                    $this->assertStringNotContainsString($value, $refused->getMessage());
                }
            }
        }
    }

    /**
     * Sets exactly these variables (every other name cleared), then boots the app again, so RegisterBindings and the
     * app's config/database.php read them as a task would.
     *
     * @param  array<string, string>  $variables
     */
    private function environment(array $variables): void
    {
        foreach (self::NAMES as $name) {
            $this->setEnvironment($name, false);
        }

        $this->setEnvironmentVariables($variables);
        $this->refreshApplication();
    }

    private function resolve(string $resource, bool $default): LoadTarget
    {
        return LoadTarget::resolve($resource, $default, getenv(), $this->app['config'], $this->app['db']);
    }

    private function assertRefused(string $reason, \Closure $resolve): void
    {
        try {
            $resolve();
        } catch (DataLoadRefused $refused) {
            $this->assertSame($reason, $refused->getMessage());

            return;
        }

        $this->fail("expected the refusal: {$reason}");
    }
}
