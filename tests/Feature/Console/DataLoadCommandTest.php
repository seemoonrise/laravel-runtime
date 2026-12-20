<?php

// Feature tests for `moonrise:data:load` (R90) against a real MySQL server and a real mysqldump file
// (tests/fixtures/data-load/cloud-dump.sql, taken with the dump script's flags, its view's definer set to root): it
// refuses a database that holds data without --replace, deleting nothing; with --replace (or into a database that holds
// none) it drops every table first, so a table only the target had is gone; it skips the rows of the queue tables the
// config names and of cache_locks while keeping their CREATE; a size or SHA-256 mismatch, an incomplete copy, or stored
// programs the server would refuse stop it before any statement; it counts every table and writes one result line; it
// refuses a binding that is not MySQL or that the app's own entry overrides; its output never holds the password.
// With --default (R91) it checks and loads the default database DB_* name, alone or behind the pointer, and refuses
// DB_* without --default, a pgsql DB_CONNECTION, and an app default connection reaching anywhere else.
// They run only with MOONRISE_TEST_MYSQL_{HOST,PORT,DATABASE,USERNAME,PASSWORD} set, for a scoped user granted one
// database whose name ends in _test (every table in it is dropped), and skip otherwise.

namespace Moonrise\Runtime\Tests\Feature\Console;

use AsyncAws\S3\S3Client;
use Illuminate\Support\Facades\Artisan;
use Moonrise\Runtime\Console\DataLoadCommand;
use Moonrise\Runtime\Data\DumpTrailer;
use Moonrise\Runtime\Data\ObjectDownload;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DataLoadCommandTest extends TestCase
{
    use SetsEnvironment;

    private const string BUCKET = 'moonrise-t-transfer-123456789012-us-east-2-an';

    private const string KEY = 'data-moves/01JF0000000000000000000000/dump.sql.gz';

    /** Every table in the fixture and its rows, as the dump's trailer reports Laravel Cloud's counts. */
    private const array SOURCE_COUNTS = ['cache' => 1, 'cache_locks' => 1, 'failed_jobs' => 1, 'jobs' => 2, 'migrations' => 2, 'posts' => 3, 'report_jobs' => 1, 'users' => 3];

    /** @var array{host: string, port: string, database: string, username: string, password: string} */
    private array $mysql;

    /** @var resource */
    private mixed $log;

    private string $directory;

    private string $served = '';

    /** @var list<string> each request the fake bucket answered */
    private array $requests = [];

    protected function setUp(): void
    {
        $mysql = self::mysqlFromTheEnvironment();

        if ($mysql === null) {
            $this->markTestSkipped('Set MOONRISE_TEST_MYSQL_HOST, _PORT, _DATABASE (ending in _test), _USERNAME and _PASSWORD to run the MySQL loader tests.');
        }

        $this->mysql = $mysql;
        $this->setEnvironmentVariables([
            'MOONRISE_DATABASE_DATABASE_DRIVER' => 'mysql',
            'MOONRISE_DATABASE_DATABASE_HOST' => $mysql['host'],
            'MOONRISE_DATABASE_DATABASE_PORT' => $mysql['port'],
            'MOONRISE_DATABASE_DATABASE_DATABASE' => $mysql['database'],
            'MOONRISE_DATABASE_DATABASE_USERNAME' => $mysql['username'],
            'MOONRISE_DATABASE_DATABASE_PASSWORD' => $mysql['password'],
        ]);
        $this->directory = sys_get_temp_dir().'/moonrise-data-load-'.bin2hex(random_bytes(6));
        mkdir($this->directory);

        parent::setUp();

        $this->emptyTheTestDatabase();
        $this->bindTheFakes();
    }

    protected function tearDown(): void
    {
        if (isset($this->mysql)) {
            $this->emptyTheTestDatabase();
            parent::tearDown();
            $this->restoreEnvironment();
            array_map('unlink', glob($this->directory.'/*') ?: []);
            rmdir($this->directory);
        }
    }

    #[Test]
    public function it_loads_a_real_mysqldump_into_a_database_that_holds_no_data_and_counts_every_table(): void
    {
        $this->sql('CREATE TABLE migrations (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, migration varchar(255) NOT NULL, batch int NOT NULL)');
        $this->sql("INSERT INTO migrations (migration, batch) VALUES ('2026_12_19_000000_moonrise_only', 1)");
        $this->sql('CREATE TABLE jobs (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, payload text)');
        $this->sql("INSERT INTO jobs (payload) VALUES ('a job Moonrise queued')");
        $this->sql('CREATE TABLE moonrise_only (id int)');

        $this->assertSame(0, $this->load());

        $this->assertSame(['active_users', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'posts', 'report_jobs', 'users'], $this->tables(), 'the table only the target had is gone; the view came over');
        $this->assertSame(['cache' => 1, 'cache_locks' => 0, 'failed_jobs' => 1, 'jobs' => 0, 'migrations' => 2, 'posts' => 3, 'report_jobs' => 0, 'users' => 3], $this->counts(), 'queue rows and locks never arrive; their tables do');
        $this->assertSame([[1, 'Ada; Lovelace', "line one\nline two;"], [2, 'O\'Brien "the" \\ admin', null], [3, 'Ünïcødé 名前', 'emoji 🌙;']], array_map(fn (array $row): array => [(int) $row[0], $row[1], $row[2]], $this->rows('SELECT id, name, note FROM users ORDER BY id')));
        $this->assertSame([['00FF0A0D3B27', 10000]], $this->rows('SELECT HEX(avatar), LENGTH((SELECT body FROM posts WHERE id = 3)) FROM posts WHERE id = 1'));
        $this->assertSame([[2]], $this->rows('SELECT COUNT(*) FROM active_users'), 'the view loaded without its foreign definer');

        $result = $this->resultLine();
        $this->assertSame(['loaded', true, true, 'rehearsal', '8.0.36', 96], [$result['outcome'], $result['targetChanged'], $result['matches'], $result['mode'], $result['sourceVersion'], $result['statements']]);
        $this->assertSame(['inserted' => 3, 'count' => 3, 'source' => 3], $result['tables']['users']);
        $this->assertSame(['inserted' => 0, 'count' => 0, 'source' => 2], $result['tables']['jobs']);
        $this->assertSame(['cache_locks' => 1, 'jobs' => 1, 'report_jobs' => 1], $result['skippedInserts']);
        $this->assertSame([hash('sha256', $this->served), strlen($this->served)], [$result['sha256'], $result['bytes']]);
        $this->assertSame(['GET '.self::BUCKET.'/'.self::KEY], $this->requests);
        $this->assertSame([], glob($this->directory.'/*'), 'the downloaded copy is deleted');
    }

    #[Test]
    public function it_refuses_a_database_that_holds_data_without_replace_and_deletes_nothing(): void
    {
        $this->sql('CREATE TABLE users (id int, email varchar(64))');
        $this->sql("INSERT INTO users VALUES (1, 'kept@example.test')");
        $this->sql('CREATE TABLE posts (id int)');

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load());

        $this->assertSame(['posts', 'users'], $this->tables());
        $this->assertSame([[1, 'kept@example.test']], $this->rows('SELECT id, email FROM users'));
        $this->assertSame([], $this->requests, 'refused before the download');
        $this->assertSame(['outcome' => 'refused', 'targetChanged' => false, 'reason' => 'database already holds data (users): run with --replace to replace it', 'tablesWithRows' => ['users']], array_intersect_key($this->resultLine(), array_flip(['outcome', 'targetChanged', 'reason', 'tablesWithRows'])));
    }

    #[Test]
    public function with_replace_it_drops_every_table_and_view_first(): void
    {
        $this->sql('CREATE TABLE users (id int, email varchar(64))');
        $this->sql("INSERT INTO users VALUES (99, 'old@example.test')");
        $this->sql('CREATE TABLE moonrise_only (id int)');
        $this->sql('INSERT INTO moonrise_only VALUES (1)');
        $this->sql('CREATE VIEW moonrise_view AS SELECT id FROM moonrise_only');

        $this->assertSame(0, $this->load(['--replace' => true]));

        $this->assertSame(['active_users', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'posts', 'report_jobs', 'users'], $this->tables());
        $this->assertSame([[1], [2], [3]], $this->rows('SELECT id FROM users ORDER BY id'));
        $this->assertTrue($this->resultLine()['matches']);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function mismatches(): array
    {
        return [
            'another SHA-256' => [['--sha256' => str_repeat('ab', 32)], 'the copy\'s SHA-256 is not the one the dump reported'],
            'another size' => [['--bytes' => '12'], 'the copy in the bucket is %d bytes, not the 12 expected'],
        ];
    }

    /**
     * @param  array<string, string>  $options
     */
    #[Test]
    #[DataProvider('mismatches')]
    public function a_size_or_sha256_mismatch_refuses_before_any_statement(array $options, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load($options));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame(['refused', false, sprintf($reason, strlen($this->served))], [$this->resultLine()['outcome'], $this->resultLine()['targetChanged'], $this->resultLine()['reason']]);
        $this->assertSame([], glob($this->directory.'/*'));
    }

    /**
     * Each copy is built from the fixture with the trailer that fingerprints it (self::trailer), so only the defect
     * named stops the load.
     *
     * @return array<string, array{\Closure(string): string, string}>
     */
    public static function incompleteCopies(): array
    {
        return [
            'no trailer' => [fn (string $dump): string => gzencode($dump, 1), 'the copy is incomplete: it has no moonrise-dump trailer'],
            'no Dump completed line' => [fn (string $dump): string => self::gzipped((string) preg_replace('/^-- Dump completed.*\n/m', '', $dump)), 'the copy is incomplete: mysqldump did not reach its end'],
            'a cut gzip stream' => [fn (string $dump): string => substr(gzencode($dump.self::trailer($dump), 1), 0, -200), 'the copy ends early: its gzip stream is cut'],
            'a last statement that never ends' => [fn (string $dump): string => gzencode($dump."INSERT INTO `users` VALUES (4,'cut',\n", 1), 'the copy is incomplete: its last statement never ends'],
            'format 1, without a fingerprint' => [fn (string $dump): string => gzencode($dump.'-- moonrise-dump {"format":1,"mode":"rehearsal","sourceVersion":null,"counts":{}}'."\n", 1), 'the copy\'s moonrise-dump trailer is format 1: this runtime reads format 2'],
        ];
    }

    /**
     * @param  \Closure(string): string  $gzip
     */
    #[Test]
    #[DataProvider('incompleteCopies')]
    public function an_incomplete_copy_refuses_before_any_statement(\Closure $gzip, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load(gzip: $gzip($this->fixture())));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame(['refused', $reason], [$this->resultLine()['outcome'], $this->resultLine()['reason']]);
    }

    /**
     * R15: the trailer fingerprints every byte before it, and the loader always checks it in its one read, before
     * the drop. Here the copy was changed after the dump (same length, then one byte more), and --bytes and --sha256,
     * taken over the changed file, cannot catch it.
     *
     * @return array<string, array{\Closure(string): string, string}>
     */
    public static function tamperedCopies(): array
    {
        return [
            'a changed value' => [fn (string $dump): string => str_replace('Ada; Lovelace', 'Eve; Lovelace', $dump), 'the copy does not match its trailer: the SHA-256 of what comes before it differs'],
            'a byte more' => [fn (string $dump): string => str_replace('-- Dump completed', "\n-- Dump completed", $dump), 'the copy does not match its trailer: %d bytes come before it, the trailer says %d'],
        ];
    }

    /**
     * @param  \Closure(string): string  $tamper
     */
    #[Test]
    #[DataProvider('tamperedCopies')]
    public function a_copy_that_does_not_match_its_trailer_is_refused_before_the_drop(\Closure $tamper, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');
        $dump = $this->fixture();
        $changed = $tamper($dump);

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load(gzip: gzencode($changed, 1).gzencode(self::trailer($dump), 1)));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame(['refused', false, sprintf($reason, strlen($changed), strlen($dump))], [$this->resultLine()['outcome'], $this->resultLine()['targetChanged'], $this->resultLine()['reason']]);
    }

    /** R15, route B: the dump reported no size or SHA-256; the trailer is the integrity check, and S3 gives the size. */
    #[Test]
    public function without_bytes_or_sha256_a_copy_with_a_good_trailer_loads(): void
    {
        $this->assertSame(0, $this->load(['--bytes' => null, '--sha256' => null]));

        $result = $this->resultLine();
        $this->assertSame(['loaded', true, strlen($this->served), hash('sha256', $this->served)], [$result['outcome'], $result['matches'], $result['bytes'], $result['sha256']]);
    }

    /** R13: with binary logging on and log_bin_trust_function_creators off, the first trigger would fail after the drop. */
    #[Test]
    public function a_copy_with_triggers_is_refused_before_the_drop_when_the_server_would_refuse_them(): void
    {
        [$logBin, $trusted] = array_map('intval', $this->rows('SELECT @@GLOBAL.log_bin, @@GLOBAL.log_bin_trust_function_creators')[0]);

        if ($logBin !== 1 || $trusted !== 0) {
            $this->markTestSkipped('This server lets the test user create triggers (binary logging off, or log_bin_trust_function_creators on).');
        }

        $this->sql('CREATE TABLE keep_me (id int)');
        $trigger = "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `users_bi` BEFORE INSERT ON `users` FOR EACH ROW SET NEW.name = UPPER(NEW.name) */;;\nDELIMITER ;\n";

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load(gzip: $this->gzip(str_replace("/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n", $trigger."/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n", $this->fixture()))));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame(DataLoadCommand::STORED_PROGRAMS_REFUSED, $this->resultLine()['reason']);
        $this->assertSame(['GET '.self::BUCKET.'/'.self::KEY], $this->requests, 'refused after the download and its read-through, before the drop');

        Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true]);
        $this->assertFalse($this->resultLine()['storedProgramsAllowed'], '--check says so before a copy is made');
    }

    /**
     * R13's database setting is deferred (DESIGN 10j): the refusal must not send the owner to deploy for a setting
     * Moonrise does not make, and says what they can do instead.
     */
    #[Test]
    public function the_stored_programs_refusal_names_what_the_owner_can_do_now(): void
    {
        $this->assertSame('This copy has triggers, functions or procedures, and Moonrise\'s database does not let the app\'s user create them yet. Copy an app without them, or ask Moonrise to support them.', DataLoadCommand::STORED_PROGRAMS_REFUSED);
        $this->assertStringNotContainsStringIgnoringCase('deploy', DataLoadCommand::STORED_PROGRAMS_REFUSED);
    }

    /** The other case: a copy without triggers or routines (its view needs no trust) loads on the same server. */
    #[Test]
    public function a_copy_without_triggers_or_routines_loads_whatever_the_servers_setting(): void
    {
        $this->assertStringNotContainsString('TRIGGER', $this->fixture());

        $this->assertSame(0, $this->load());

        $this->assertContains('active_users', $this->tables());
    }

    #[Test]
    public function a_failing_statement_after_the_drop_says_the_database_is_partly_copied_without_the_value(): void
    {
        $dump = (string) preg_replace('/^(INSERT INTO `users` VALUES .*;)$/m', "$1\nINSERT INTO `users` VALUES (1,'Twin','ada@example.test',NULL,NULL);", $this->fixture(), 1);

        $this->assertSame(1, $this->load(gzip: $this->gzip($dump)));

        $result = $this->resultLine();
        $this->assertSame(['failed', true, 8], [$result['outcome'], $result['targetChanged'], $result['tablesInDump']]);
        $this->assertMatchesRegularExpression('/^statement \d+ of 100 \(INSERT INTO users\) failed: MySQL error 1062 \(23000\): Duplicate entry \'\?\' for key \'\?\'$/', $result['reason']);
        $this->assertGreaterThanOrEqual(1, $result['tablesLoaded']);
        $this->assertStringNotContainsString('example.test', $this->everythingPrinted());
    }

    /**
     * @return array<string, array{array<string, string>, ?array<string, mixed>, string}>
     */
    public static function unusableTargets(): array
    {
        return [
            'a pgsql binding' => [['MOONRISE_DATABASE_DATABASE_DRIVER' => 'pgsql'], null, 'database is a pgsql database: Moonrise loads into MySQL only'],
            'the app\'s own entry reaching elsewhere' => [[], ['database.connections.database.host' => 'laravel-cloud-db.internal'], 'database.connections.database is the app\'s own entry, not Moonrise\'s binding for database'],
            'the app\'s own read and write split' => [[], ['database.connections.database.write' => ['host' => ['laravel-cloud-db.internal']]], 'database.connections.database is the app\'s own entry, not Moonrise\'s binding for database'],
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>|null  $config
     */
    #[Test]
    #[DataProvider('unusableTargets')]
    public function it_refuses_a_target_that_is_not_moonrises_mysql_binding(array $environment, ?array $config, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');
        $this->setEnvironmentVariables($environment);
        $this->refreshApplication();
        $this->bindTheFakes();
        config($config ?? []);

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load());

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame([], $this->requests);
        $this->assertSame(['refused', $reason], [$this->resultLine()['outcome'], $this->resultLine()['reason']]);
    }

    #[Test]
    public function a_resource_without_a_binding_is_refused(): void
    {
        $this->assertSame(DataLoadCommand::EXIT_REFUSED, Artisan::call('moonrise:data:load', ['resource' => 'reports', '--check' => true]));

        $this->assertSame('this workload has no binding for reports', $this->resultLine()['reason']);
    }

    /**
     * R91: an environment with one managed database has DB_* alone (no MOONRISE_DATABASE_* at all), as Assisty's
     * container did in the first live rehearsal. With --default the check and the load reach it through the app's
     * default connection; without it the loader still refuses.
     */
    #[Test]
    public function with_default_it_checks_and_loads_the_one_database_db_star_names(): void
    {
        $this->defaultDatabaseOnly();
        $this->sql('CREATE TABLE keep_me (id int)');

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true]));
        $this->assertSame('this workload has no binding for database', $this->resultLine()['reason']);

        $this->assertSame(0, Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true, '--default' => true]));
        $this->assertSame(['checked', $this->mysql['database'], true], [$this->resultLine()['outcome'], $this->resultLine()['database'], $this->resultLine()['empty']]);

        $this->assertSame(0, $this->load(['--default' => true]));
        $this->assertSame('loaded', $this->resultLine()['outcome']);
        $this->assertSame(['active_users', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'migrations', 'posts', 'report_jobs', 'users'], $this->tables());
        $this->assertStringNotContainsString($this->mysql['password'], $this->everythingPrinted());
    }

    /**
     * R91: two or more databases write the pointer beside DB_*; --default reaches the database it names.
     */
    #[Test]
    public function with_default_it_checks_the_database_the_pointer_names(): void
    {
        $this->defaultDatabaseOnly(['MOONRISE_DATABASE_DEFAULT' => 'database']);
        config(['database.connections.mysql.host' => 'laravel-cloud-db.internal']);

        $this->assertSame(0, Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true, '--default' => true]));
        $this->assertSame(['checked', $this->mysql['database']], [$this->resultLine()['outcome'], $this->resultLine()['database']], 'Moonrise\'s own connection for the pointer, not the app\'s mysql entry');
    }

    /**
     * @return array<string, array{array<string, string>, array<string, mixed>, string}>
     */
    public static function unusableDefaults(): array
    {
        return [
            'DB_CONNECTION pgsql' => [['DB_CONNECTION' => 'pgsql'], [], 'database is a pgsql database: Moonrise loads into MySQL only'],
            'the default connection reaching elsewhere' => [[], ['database.connections.mysql.host' => 'laravel-cloud-db.internal'], 'database.connections.mysql, the app\'s default connection, is not one MySQL connection to DB_HOST, DB_PORT, DB_DATABASE and DB_USERNAME'],
            'the default connection in another database' => [[], ['database.connections.mysql.database' => 'mysql'], 'database.connections.mysql, the app\'s default connection, is not one MySQL connection to DB_HOST, DB_PORT, DB_DATABASE and DB_USERNAME'],
            'a pointer naming another database' => [['MOONRISE_DATABASE_DEFAULT' => 'reports'], [], 'database is not this workload\'s default database: MOONRISE_DATABASE_DEFAULT names another'],
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>  $config
     */
    #[Test]
    #[DataProvider('unusableDefaults')]
    public function with_default_it_refuses_a_default_it_cannot_prove_changing_nothing(array $environment, array $config, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');
        $this->defaultDatabaseOnly($environment);
        config($config);

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load(['--default' => true, '--replace' => true]));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame([], $this->requests);
        $this->assertSame(['refused', $reason], [$this->resultLine()['outcome'], $this->resultLine()['reason']]);
    }

    /**
     * @return array<string, array{array<string, string|null>, string}>
     */
    public static function unusableInputs(): array
    {
        return [
            'no bucket' => [['--bucket' => null], '--bucket must name the transfer bucket'],
            'a key outside data-moves' => [['--key' => 'build/app.js'], '--key must name the copy under data-moves/'],
            'a climbing key' => [['--key' => 'data-moves/../build/app.js'], '--key must name the copy under data-moves/'],
            'a size that is not a number' => [['--bytes' => '12kB'], '--bytes must be the copy\'s size in bytes'],
            'a SHA-256 that is not hex' => [['--sha256' => str_repeat('z', 64)], '--sha256 must be the copy\'s SHA-256, 64 hexadecimal characters'],
        ];
    }

    /**
     * @param  array<string, string|null>  $options
     */
    #[Test]
    #[DataProvider('unusableInputs')]
    public function it_refuses_inputs_it_cannot_use_before_anything(array $options, string $reason): void
    {
        $this->sql('CREATE TABLE keep_me (id int)');

        $this->assertSame(DataLoadCommand::EXIT_REFUSED, $this->load($options));

        $this->assertSame(['keep_me'], $this->tables());
        $this->assertSame([], $this->requests);
        $this->assertSame($reason, $this->resultLine()['reason']);
    }

    #[Test]
    public function check_reports_the_tables_and_whether_the_database_holds_data_changing_nothing(): void
    {
        $this->sql('CREATE TABLE users (id int)');
        $this->sql('INSERT INTO users VALUES (1)');
        $this->sql('CREATE TABLE posts (id int)');
        $this->sql('CREATE TABLE migrations (id int)');
        $this->sql('INSERT INTO migrations VALUES (1)');
        $this->sql('CREATE TABLE report_jobs (id int)');
        $this->sql('INSERT INTO report_jobs VALUES (1)');
        $this->sql('CREATE VIEW recent AS SELECT id FROM users');

        $this->assertSame(0, Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true]));

        $result = $this->resultLine();
        $this->assertSame(['checked', $this->mysql['database'], false, ['users']], [$result['outcome'], $result['database'], $result['empty'], $result['tablesWithRows']]);
        $this->assertSame(['migrations' => true, 'posts' => false, 'report_jobs' => true, 'users' => true], $result['tables']);
        $this->assertSame(['recent'], $result['views']);
        $this->assertSame(['cache_locks', 'jobs', 'migrations', 'report_jobs'], $this->sorted($result['ignored']));
        $this->assertNotSame('', $result['serverVersion']);
        $this->assertIsInt($result['freeBytes']);
        $this->assertSame(['migrations', 'posts', 'recent', 'report_jobs', 'users'], $this->tables());
        $this->assertSame([], $this->requests);

        $this->sql('DELETE FROM users');
        Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true]);
        $this->assertTrue($this->resultLine()['empty'], 'rows in migrations and a queue table do not make it hold data');
    }

    #[Test]
    public function it_writes_progress_lines_then_exactly_one_result_line(): void
    {
        config(['moonrise.data.progress_seconds' => 0]);

        $this->assertSame(0, $this->load());

        $lines = $this->lines();
        $phases = array_column($lines, 'phase');
        $this->assertSame('result', end($phases));
        $this->assertSame(1, count(array_keys($phases, 'result', true)));
        $this->assertSame(['downloading', 'verifying', 'dropping', 'loading', 'result'], array_values(array_unique($phases)));
        $this->assertContains('users', array_column(array_filter($lines, fn (array $line): bool => $line['phase'] === 'loading'), 'table'));
        $this->assertSame(['database'], array_values(array_unique(array_column($lines, 'resource'))));
    }

    #[Test]
    public function nothing_it_prints_holds_the_password(): void
    {
        $this->assertSame(0, $this->load());
        $printed = Artisan::output();
        $this->assertSame(1, $this->load(gzip: $this->gzip(str_replace('CREATE TABLE `posts`', 'CREATE TABLE `posts` BROKEN', $this->fixture())), options: ['--replace' => true]));
        $printed .= $this->everythingPrinted();

        $this->setEnvironment('MOONRISE_DATABASE_DATABASE_PASSWORD', 'wrong-'.$this->mysql['password']);
        $this->refreshApplication();
        $this->bindTheFakes();
        $this->assertSame(DataLoadCommand::EXIT_REFUSED, Artisan::call('moonrise:data:load', ['resource' => 'database', '--check' => true]));
        $this->assertStringStartsWith('cannot connect to database: ', $this->resultLine()['reason']);
        $printed .= $this->everythingPrinted();

        $this->assertSame(['loaded', 'failed', 'refused'], array_column(array_filter($this->allResults($printed)), 'outcome'));
        $this->assertStringNotContainsString($this->mysql['password'], $printed);
    }

    /**
     * Runs the load with the fixture (or the given gzip) served by the fake bucket.
     *
     * @param  array<string, mixed>  $options
     */
    private function load(array $options = [], ?string $gzip = null): int
    {
        $this->served = $gzip ?? $this->gzip($this->fixture());

        $arguments = ['resource' => 'database', '--bucket' => self::BUCKET, '--key' => self::KEY, '--bytes' => (string) strlen($this->served), '--sha256' => hash('sha256', $this->served), ...$options];

        return Artisan::call('moonrise:data:load', array_filter($arguments, fn (mixed $value): bool => $value !== null));
    }

    /**
     * The default database as the compiler writes it (DB_* and DB_PASSWORD, plus the pointer when given), with no
     * named binding, and the app booted again so its config/database.php reads them.
     *
     * @param  array<string, string>  $changes
     */
    private function defaultDatabaseOnly(array $changes = []): void
    {
        foreach (['DRIVER', 'HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $field) {
            $this->setEnvironment("MOONRISE_DATABASE_DATABASE_{$field}", false);
        }

        $this->setEnvironmentVariables([
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $this->mysql['host'],
            'DB_PORT' => $this->mysql['port'],
            'DB_DATABASE' => $this->mysql['database'],
            'DB_USERNAME' => $this->mysql['username'],
            'DB_PASSWORD' => $this->mysql['password'],
            ...$changes,
        ]);
        $this->refreshApplication();
        $this->bindTheFakes();
    }

    private function fixture(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/fixtures/data-load/cloud-dump.sql');
    }

    /** mysqldump's output gzipped, the trailer appended as its own member, as the dump script writes it. */
    private function gzip(string $dump): string
    {
        return self::gzipped($dump);
    }

    private static function gzipped(string $dump): string
    {
        return gzencode($dump, 1).gzencode(self::trailer($dump), 1);
    }

    /** The trailer line that fingerprints this mysqldump output. */
    private static function trailer(string $dump): string
    {
        return (new DumpTrailer('rehearsal', '8.0.36', strlen($dump), hash('sha256', $dump), self::SOURCE_COUNTS))->line();
    }

    private function bindTheFakes(): void
    {
        $this->log = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->log));
        config([
            'moonrise.data.directory' => $this->directory,
            'moonrise.data.progress_seconds' => 3600,
            'queue.connections.reports-database' => ['driver' => 'database', 'connection' => null, 'table' => 'report_jobs', 'queue' => 'reports'],
        ]);

        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requests[] = $method.' '.str_replace('https://', '', str_replace('.s3.us-east-2.amazonaws.com', '', $url));

            return new MockResponse($this->served, ['http_code' => 200, 'response_headers' => ['content-length' => (string) strlen($this->served)]]);
        });
        $this->app->instance(ObjectDownload::class, new ObjectDownload(new S3Client(['region' => 'us-east-2', 'accessKeyId' => 'test', 'accessKeySecret' => 'test'], httpClient: $http)));
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->log);

        return array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", (string) stream_get_contents($this->log)))));
    }

    /** @return array<string, mixed> the last result line */
    private function resultLine(): array
    {
        $results = array_values(array_filter($this->lines(), fn (array $line): bool => $line['phase'] === 'result'));

        return $results[array_key_last($results)];
    }

    /** @return list<?array<string, mixed>> */
    private function allResults(string $printed): array
    {
        return array_map(fn (string $line): ?array => str_contains($line, '"phase":"result"') ? json_decode($line, true) : null, explode("\n", $printed));
    }

    private function everythingPrinted(): string
    {
        rewind($this->log);

        return Artisan::output()."\n".stream_get_contents($this->log);
    }

    /** @return list<string> every table and view in the test database */
    private function tables(): array
    {
        return $this->sorted(array_column($this->rows('SHOW FULL TABLES'), 0));
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];

        foreach ($this->rows("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as [$table]) {
            $counts[$table] = (int) $this->rows("SELECT COUNT(*) FROM `{$table}`")[0][0];
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values, SORT_STRING);

        return $values;
    }

    /** @return list<list<mixed>> */
    private function rows(string $query): array
    {
        return $this->pdo()->query($query)->fetchAll(PDO::FETCH_NUM);
    }

    private function sql(string $statement): void
    {
        $this->pdo()->exec($statement);
    }

    /**
     * A connection of the test's own, to the test database only: every listing is SHOW FULL TABLES (this database,
     * never the server's others), and it refuses a current database whose name does not end in _test.
     */
    private function pdo(): PDO
    {
        $pdo = new PDO("mysql:host={$this->mysql['host']};port={$this->mysql['port']};dbname={$this->mysql['database']};charset=utf8mb4", $this->mysql['username'], $this->mysql['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        if (! str_ends_with((string) $pdo->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
            $this->fail('the MySQL tests run only in a database whose name ends in _test');
        }

        return $pdo;
    }

    private function emptyTheTestDatabase(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
            $pdo->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ').'`'.str_replace('`', '``', $name).'`');
        }
    }

    /** @return array{host: string, port: string, database: string, username: string, password: string}|null */
    private static function mysqlFromTheEnvironment(): ?array
    {
        $mysql = [];

        foreach (['host', 'port', 'database', 'username', 'password'] as $field) {
            $value = getenv('MOONRISE_TEST_MYSQL_'.strtoupper($field));

            if (! is_string($value) || $value === '') {
                return null;
            }

            $mysql[$field] = $value;
        }

        return str_ends_with($mysql['database'], '_test') && extension_loaded('pdo_mysql') ? $mysql : null;
    }
}
