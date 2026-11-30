<?php

// Feature tests for the generation-aware failed-job store (M5-D6), which replaces Laravel's database-uuids provider on both targets: a failure is one row per uuid; the same failure recorded again (a duplicate delivery, the same generation) changes nothing; a retried job (a new moonriseFailureGeneration) that fails again replaces its row's payload, exception and time in place, keeping the uuid batches count by. Container workers (queue:work) record through it too. Other drivers are left as they are. How it writes, seen through the queries with row locks made visible on SQLite: a new failure takes no locking read before its insert (on InnoDB that read locks a gap, and two failures in one gap deadlock), also inside a caller's transaction; a row that is there is locked by record and never inserted over; a row forgotten between being seen and being locked is written again, a bounded number of times; a deadlock in either step is tried again. A payload without a uuid goes to Laravel's provider.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\Support\Queue\LockRevealingSQLiteGrammar;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class GenerationAwareFailedJobProviderTest extends TestCase
{
    /** @var array<string, string> queue.failed; a #[DefineEnvironment] method (which runs first) may change it */
    private array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    /** MySQL's deadlock as its driver raises it: the SQLSTATE and the driver's own message. */
    private const array DEADLOCK = ['40001', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'];

    /** MySQL's lock wait timeout as its driver raises it. */
    private const array LOCK_WAIT_TIMEOUT = ['HY000', 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'];

    /** @var list<string> the SQL of every statement since listenToStatements(), row locks written as comments */
    private array $statements = [];

    /** @var list<string> the statements and transaction boundaries (begin, savepoint, rollback, commit) in order */
    private array $journal = [];

    private bool $listenerWriting = false;

    /** Whether the listeners record and react: on from listenToStatements() until a test turns it off to read its results. */
    private bool $listening = false;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.failed', $this->failedJobStore);
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    #[Test]
    public function database_uuids_is_recorded_through_the_generation_aware_store(): void
    {
        $this->assertInstanceOf(GenerationAwareFailedJobProvider::class, $this->app['queue.failer']);
    }

    #[Test]
    #[DefineEnvironment('useTheNullDriver')]
    public function other_drivers_are_left_as_they_are(): void
    {
        $this->assertNotInstanceOf(DatabaseUuidFailedJobProvider::class, $this->app['queue.failer']);
    }

    #[Test]
    public function the_same_failure_recorded_twice_is_one_row_unchanged(): void
    {
        $failer = $this->app['queue.failer'];

        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('duplicate delivery'));

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('first', (string) DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    public function a_retried_jobs_new_failure_replaces_its_row_in_place(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $id = DB::table('failed_jobs')->value('id');

        $failer->log('redis', 'reports-redis', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));

        $row = DB::table('failed_jobs')->first();
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame($id, $row->id);
        $this->assertStringContainsString('after the retry', $row->exception);
        $this->assertSame('01JRETRY', json_decode($row->payload, true)['moonriseFailureGeneration']);
        $this->assertSame('redis', $row->connection);

        $failer->log('redis', 'reports-redis', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('its duplicate delivery'));
        $this->assertStringContainsString('after the retry', (string) DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    public function a_late_delivery_of_an_older_generation_never_replaces_a_newer_failure(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('original'));
        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JB'), new RuntimeException('retry B'));

        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('a late original'));
        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JA'), new RuntimeException('a late retry A'));

        $this->assertStringContainsString('retry B', (string) DB::table('failed_jobs')->value('exception'));
        $this->assertSame('01JB', json_decode((string) DB::table('failed_jobs')->value('payload'), true)['moonriseFailureGeneration']);
    }

    #[Test]
    public function a_retry_generation_always_sorts_after_the_one_it_replaces(): void
    {
        $ahead = 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ';

        $retried = GenerationAwareFailedJobProvider::withNewGeneration($this->payload('job-1', generation: $ahead));

        $this->assertTrue(GenerationAwareFailedJobProvider::isNewer(GenerationAwareFailedJobProvider::generationOf($retried), $ahead), 'Even when another process\'s clock was ahead.');
    }

    #[Test]
    public function a_container_worker_records_through_it(): void
    {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Queue::connection('database')->pushRaw($this->payload('job-1', maxTries: 1), 'default');

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function a_retry_of_a_retry_replaces_the_row_again(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JA'), new RuntimeException('retry A'));

        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JB'), new RuntimeException('retry B'));

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('retry B', (string) DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    public function a_payload_without_a_uuid_is_left_to_laravels_provider(): void
    {
        $this->listenToStatements();

        $this->app['queue.failer']->log('sqs', 'reports', json_encode(['uuid' => '', 'displayName' => 'NoKey', 'data' => []]), new RuntimeException('no key'));

        $this->assertCount(1, $this->statements, 'Laravel\'s provider writes one plain insert and reads nothing.');
        $this->assertStringStartsWith('insert into "failed_jobs"', $this->statements[0]);
        $this->assertSame([''], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function a_new_failure_is_one_plain_insert_with_nothing_locked_or_written_before_it(): void
    {
        $this->listenToStatements();

        $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));

        $this->assertNothingLockedOrWrittenBeforeTheInsert();
        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function a_new_failure_inside_a_callers_transaction_is_one_plain_insert_with_nothing_locked_or_written_before_it(): void
    {
        $this->listenToStatements();

        DB::connection('testing')->transaction(function (): void {
            $this->assertFalse($this->app['queue.failer']->commitsAtOnce());
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        });

        $this->assertNothingLockedOrWrittenBeforeTheInsert();
        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function a_failure_whose_row_is_there_is_locked_by_its_row_and_never_inserted(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $this->listenToStatements();

        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));

        $this->assertSame(['plain read', 'locked read', 'update'], $this->steps(), 'No insert, so no shared lock taken on the row before its update lock.');
        $this->assertStringContainsString('after the retry', (string) DB::table('failed_jobs')->value('exception'));
    }

    /** @return array<string, array{string|null, string, string}> the generation already there, the arriving one, the one that must win */
    public static function arrivalOrders(): array
    {
        return [
            'the older lands first, the newer arrives' => [null, '01JB', '01JB'],
            'the newer lands first, the older arrives' => ['01JB', '01JA', '01JB'],
        ];
    }

    #[Test]
    #[DataProvider('arrivalOrders')]
    public function a_duplicate_landing_between_the_read_and_the_insert_falls_to_the_compare(?string $there, string $arriving, string $wins): void
    {
        $this->listenToStatements(after: function (string $sql) use ($there): void {
            if (self::isThePlainRead($sql)) {
                $this->insertRow('job-1', $there, 'another writer');
            }
        });

        $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1', generation: $arriving), new RuntimeException('arriving'));
        $this->listening = false;

        $this->assertSame(array_merge(['plain read', 'insert', 'locked read'], $there === null ? ['update'] : []), $this->steps());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame($wins, GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->value('payload')));
    }

    #[Test]
    public function a_duplicate_inside_a_callers_transaction_rolls_back_only_its_own_savepoint(): void
    {
        $this->listenToStatements(after: function (string $sql): void {
            if (self::isThePlainRead($sql)) {
                $this->insertRow('job-1', null, 'another writer');
            }
        });

        DB::connection('testing')->transaction(function (): void {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));
        });
        $this->listening = false;

        $insert = array_search('insert into "failed_jobs" ("uuid", "connection", "queue", "payload", "exception", "failed_at") values (?, ?, ?, ?, ?, ?)', $this->journal, true);
        $this->assertIsInt($insert, 'The store\'s plain insert is in the log.');
        $this->assertSame('begin', $this->journal[0], 'The caller\'s transaction.');
        $this->assertSame('savepoint trans2', $this->journal[$insert - 1], 'The insert runs in its own savepoint.');
        $this->assertSame('rollback to savepoint trans2', $this->journal[$insert + 1], 'The duplicate rolls back that savepoint alone.');
        $this->assertSame('savepoint trans2', $this->journal[$insert + 2], 'The compare runs in a savepoint of its own.');
        $this->assertStringEndsWith('/* for update */', $this->journal[$insert + 3]);
        $this->assertSame('01JRETRY', GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->where('uuid', 'job-1')->value('payload')));
    }

    #[Test]
    public function a_replica_that_still_shows_a_forgotten_row_is_never_asked(): void
    {
        $replica = new PDO('sqlite::memory:');
        $replica->exec('create table "failed_jobs" ("id" integer primary key autoincrement not null, "uuid" varchar not null unique, "connection" text not null, "queue" text not null, "payload" text not null, "exception" text not null, "failed_at" datetime)');
        $replica->exec("insert into \"failed_jobs\" (\"uuid\", \"connection\", \"queue\", \"payload\", \"exception\") values ('job-1', 'sqs', 'reports', '{\"uuid\":\"job-1\"}', 'forgotten on the primary')");
        $connection = DB::connection('testing');
        $connection->setReadPdo($replica);
        $this->listenToStatements();

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));
        } finally {
            $connection->setReadPdo(null);
        }

        $this->assertSame(['plain read', 'insert'], $this->steps(), 'The plain read went to the write connection, which has no row.');
        $this->assertSame('01JRETRY', GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->where('uuid', 'job-1')->value('payload')));
    }

    #[Test]
    public function a_row_seen_and_then_gone_is_inserted_without_reading_again(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $this->listenToStatements(after: function (string $sql): void {
            if (self::isThePlainRead($sql)) {
                DB::table('failed_jobs')->where('uuid', 'job-1')->delete();
            }
        });

        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));
        $this->listening = false;

        $this->assertSame(['plain read', 'locked read', 'insert'], $this->steps());
        $this->assertSame('01JRETRY', GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->value('payload')));
    }

    #[Test]
    public function a_stale_snapshot_inside_a_callers_transaction_is_read_once(): void
    {
        $this->listenToStatements(
            before: function (string $sql): void {
                if (self::isThePlainRead($sql)) {
                    $this->insertRow('job-1', null, 'still in the snapshot');
                }
            },
            after: function (string $sql): void {
                if (self::isThePlainRead($sql)) {
                    DB::table('failed_jobs')->where('uuid', 'job-1')->delete();
                }
            },
        );

        DB::connection('testing')->transaction(function (): void {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));
        });
        $this->listening = false;

        $this->assertSame(['plain read', 'locked read', 'insert'], $this->steps());
        $this->assertSame('01JRETRY', GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->value('payload')));
    }

    #[Test]
    public function an_insert_refused_by_another_unique_key_fails_loudly_after_a_bounded_number_of_rounds(): void
    {
        Schema::table('failed_jobs', function (Blueprint $table): void {
            $table->unique('queue');
        });
        $this->insertRow('another-job', null, 'holds the queue name');
        $this->listenToStatements();
        $thrown = null;

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        $this->assertNotNull($thrown, 'A failure that can never be written must not pass in silence.');
        $this->assertStringContainsString('[job-1]', $thrown->getMessage());
        $this->assertInstanceOf(UniqueConstraintViolationException::class, $thrown->getPrevious(), 'The refusal itself goes out with it.');
        $this->assertSame(['plain read', 'insert', 'locked read', 'insert', 'locked read', 'insert', 'locked read'], $this->steps());
        $this->assertSame(['another-job'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function an_insert_error_other_than_a_duplicate_goes_out_unchanged(): void
    {
        Schema::drop('failed_jobs');
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
            $table->text('required_by_the_app');
        });
        $thrown = null;

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        } catch (QueryException $failure) {
            $thrown = $failure;
        }

        $this->assertNotNull($thrown);
        $this->assertNotInstanceOf(UniqueConstraintViolationException::class, $thrown);
        $this->assertStringContainsString('NOT NULL', $thrown->getMessage());
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'Nothing is written in its place.');
    }

    /** @return array<string, array{string, array{string, string}, bool}> the step, the driver error scripted once, whether it is tried again */
    public static function scriptedErrors(): array
    {
        return [
            'insert, deadlock' => ['insert', self::DEADLOCK, true],
            'insert, lock wait timeout' => ['insert', self::LOCK_WAIT_TIMEOUT, false],
            'compare, deadlock' => ['compare', self::DEADLOCK, true],
            'compare, lock wait timeout' => ['compare', self::LOCK_WAIT_TIMEOUT, false],
            'forget, deadlock' => ['forget', self::DEADLOCK, true],
            'forget, lock wait timeout' => ['forget', self::LOCK_WAIT_TIMEOUT, false],
        ];
    }

    #[Test]
    #[DataProvider('scriptedErrors')]
    public function only_an_error_that_fails_at_once_is_tried_again(string $step, array $error, bool $triedAgain): void
    {
        $failer = $this->app['queue.failer'];

        if ($step !== 'insert') {
            $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        }

        $this->scriptErrors($step === 'insert' ? 'insert' : 'locked read', $error, 1);
        $thrown = null;

        try {
            match ($step) {
                'insert' => $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first')),
                'compare' => $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry')),
                'forget' => $failer->forgetIfGeneration('job-1', null),
            };
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        $expected = match ($step) {
            'insert' => $triedAgain ? ['plain read', 'insert', 'insert'] : ['plain read', 'insert'],
            'compare' => $triedAgain ? ['plain read', 'locked read', 'locked read', 'update'] : ['plain read', 'locked read'],
            'forget' => $triedAgain ? ['locked read', 'locked read', 'delete'] : ['locked read'],
        };
        $this->assertSame($expected, $this->steps());
        $this->assertSame($triedAgain ? null : $error[1], $thrown?->getPrevious()?->getMessage());
    }

    /** @return array<string, array{array{string, string}, bool}> a driver's error (SQLSTATE, its own message) on the insert, whether it is run again */
    public static function driverErrors(): array
    {
        return [
            'SQLSTATE 40001, with no deadlock words (MySQL and MariaDB 1213, Galera, PostgreSQL serialization, SQL Server 1205)' => [['40001', 'SQLSTATE[40001]: Serialization failure'], true],
            'SQLSTATE 40P01, with no deadlock words (PostgreSQL deadlock)' => [['40P01', 'SQLSTATE[40P01]: 7 ERROR'], true],
            'MariaDB 1020 record changed since last read, under HY000 (snapshot isolation)' => [['HY000', "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'failed_jobs'"], true],
            'MySQL lock wait timeout 1205, under HY000' => [self::LOCK_WAIT_TIMEOUT, false],
            'SQLite database is locked, under HY000' => [['HY000', 'SQLSTATE[HY000]: General error: 5 database is locked'], false],
        ];
    }

    /** @param  array{string, string}  $error */
    #[Test]
    #[DataProvider('driverErrors')]
    public function a_driver_error_is_run_again_by_its_sqlstate_or_its_own_words(array $error, bool $runAgain): void
    {
        $this->scriptErrors('insert', $error, 1);
        $thrown = null;

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        } catch (QueryException $failure) {
            $thrown = $failure;
        }

        $this->assertSame($runAgain ? ['plain read', 'insert', 'insert'] : ['plain read', 'insert'], $this->steps());
        $this->assertSame($runAgain ? null : $error[1], $thrown?->getPrevious()?->getMessage());
    }

    #[Test]
    public function a_lock_wait_timeout_whose_statement_values_name_a_deadlock_is_not_run_again(): void
    {
        $this->scriptErrors('insert', self::LOCK_WAIT_TIMEOUT, 1);
        $thrown = null;

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('The job died: Deadlock found when trying to get lock; try restarting transaction'));
        } catch (QueryException $failure) {
            $thrown = $failure;
        }

        $this->assertStringContainsString('Deadlock found when trying to get lock', (string) $thrown?->getMessage(), 'Laravel\'s wrapper names a deadlock, from the job\'s own exception text.');
        $this->assertSame(self::LOCK_WAIT_TIMEOUT[1], $thrown?->getPrevious()?->getMessage());
        $this->assertSame(['plain read', 'insert'], $this->steps(), 'Only the driver\'s own error is judged: one wait, then it goes out.');
    }

    #[Test]
    public function a_duplicate_whose_statement_values_name_a_deadlock_is_inserted_once_and_compared(): void
    {
        $this->listenToStatements(after: function (string $sql): void {
            if (self::isThePlainRead($sql)) {
                $this->insertRow('job-1', null, 'another writer');
            }
        });

        $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('The job died: Deadlock found when trying to get lock; try restarting transaction'));
        $this->listening = false;

        $this->assertSame(['plain read', 'insert', 'locked read', 'update'], $this->steps());
        $this->assertSame('01JRETRY', GenerationAwareFailedJobProvider::generationOf((string) DB::table('failed_jobs')->value('payload')));
    }

    #[Test]
    public function a_deadlock_inside_a_callers_transaction_goes_out_untried(): void
    {
        $this->scriptErrors('insert', self::DEADLOCK, 1);
        $thrown = null;

        try {
            DB::connection('testing')->transaction(function (): void {
                $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
            });
        } catch (Throwable $failure) {
            $thrown = $failure;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('Deadlock found', $thrown->getMessage());
        $this->assertSame(['plain read', 'insert'], $this->steps(), 'The caller\'s transaction was rolled back by the deadlock; only the caller can run it again.');
    }

    #[Test]
    public function three_deadlocks_in_a_row_go_out(): void
    {
        $this->scriptErrors('insert', self::DEADLOCK, 3);
        $thrown = null;

        try {
            $this->app['queue.failer']->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        $this->assertSame(self::DEADLOCK[1], $thrown?->getPrevious()?->getMessage());
        $this->assertSame(['plain read', 'insert', 'insert', 'insert'], $this->steps());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    protected function useTheNullDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'null'];
    }

    /**
     * Records every later statement on the testing connection as it is sent (so a statement the database refuses is
     * recorded too; row locks visible) in $statements, and statements and transaction boundaries in order in $journal.
     * $before runs before and $after after each statement the store issues, never on what they write themselves.
     *
     * @param  (Closure(string): void)|null  $before
     * @param  (Closure(string, array<int, mixed>): void)|null  $after
     */
    private function listenToStatements(?Closure $before = null, ?Closure $after = null): void
    {
        $connection = DB::connection('testing');
        $connection->setQueryGrammar(new LockRevealingSQLiteGrammar($connection));
        $this->statements = [];
        $this->journal = [];
        $this->listening = true;

        $connection->beforeExecuting(function (string $sql) use ($before): void {
            if (! $this->listening || $this->listenerWriting) {
                return;
            }

            $this->statements[] = $sql;
            $this->journal[] = $sql;

            if ($before !== null) {
                $this->asTheListener(fn () => $before($sql));
            }
        });

        DB::listen(function (QueryExecuted $query) use ($after): void {
            if (! $this->listening || $this->listenerWriting) {
                return;
            }

            if ($after !== null) {
                $this->asTheListener(fn () => $after($query->sql, $query->bindings));
            }
        });

        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if (! $this->listening) {
                return;
            }

            $level = $event->connection->transactionLevel();
            $this->journal[] = $level === 1 ? 'begin' : "savepoint trans{$level}";
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if (! $this->listening) {
                return;
            }

            $level = $event->connection->transactionLevel();
            $this->journal[] = $level === 0 ? 'commit' : 'savepoint trans'.($level + 1).' kept';
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if (! $this->listening) {
                return;
            }

            $level = $event->connection->transactionLevel();
            $this->journal[] = $level === 0 ? 'rollback' : 'rollback to savepoint trans'.($level + 1);
        });
    }

    private function asTheListener(Closure $write): void
    {
        $this->listenerWriting = true;

        try {
            $write();
        } finally {
            $this->listenerWriting = false;
        }
    }

    /**
     * Raises $error, as its driver would, after the next $times statements of the given step ("insert" or "locked read").
     *
     * @param  array{string, string}  $error  the SQLSTATE and the driver's own message
     */
    private function scriptErrors(string $step, array $error, int $times): void
    {
        $this->listenToStatements(after: function (string $sql, array $bindings) use ($step, $error, &$times): void {
            if ($times > 0 && self::stepOf($sql) === $step) {
                $times--;

                throw self::driverError($error, $sql, $bindings);
            }
        });
    }

    /**
     * What a driver raises, as Laravel hands it on: its QueryException (the statement with its values put in, so its
     * message holds the payload and the job's own exception text) round the PDOException that carries the SQLSTATE
     * and the driver's own message.
     *
     * @param  array{string, string}  $error
     * @param  array<int, mixed>  $bindings
     */
    private static function driverError(array $error, string $sql, array $bindings): QueryException
    {
        [$sqlstate, $message] = $error;
        $driver = new PDOException($message);
        (new ReflectionProperty(PDOException::class, 'code'))->setValue($driver, $sqlstate);
        $driver->errorInfo = [$sqlstate, null, $message];

        return new QueryException('testing', $sql, $bindings, $driver);
    }

    private function insertRow(string $uuid, ?string $generation, string $exception): void
    {
        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'sqs', 'queue' => 'reports', 'payload' => $this->payload($uuid, generation: $generation), 'exception' => $exception]);
    }

    /**
     * For a uuid with no row: the first write is a plain insert, and before it no read of any kind locks (shared or
     * for update) and nothing is updated or deleted, so InnoDB holds no gap lock when the insert asks for its own.
     */
    private function assertNothingLockedOrWrittenBeforeTheInsert(): void
    {
        $writes = array_keys(array_filter($this->statements, fn (string $sql): bool => preg_match('/^(insert|update|delete|replace)\b/', $sql) === 1));

        $this->assertNotSame([], $writes, 'The failure was written.');
        $this->assertStringStartsWith('insert into "failed_jobs"', $this->statements[$writes[0]], 'The first write is a plain insert.');

        foreach (array_slice($this->statements, 0, $writes[0]) as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertStringNotContainsString('/* ', $sql, 'A new failure took a locking read before its insert: on InnoDB that read locks the gap, and two such failures deadlock.');
        }
    }

    /** @return list<string> the store's reads and writes of failed_jobs, named */
    private function steps(): array
    {
        return array_values(array_filter(array_map(self::stepOf(...), $this->statements), fn (?string $step): bool => $step !== null));
    }

    private static function stepOf(string $sql): ?string
    {
        return match (true) {
            str_contains($sql, '/* for update */') => 'locked read',
            str_contains($sql, '/* lock in share mode */') => 'shared read',
            self::isThePlainRead($sql) => 'plain read',
            str_starts_with($sql, 'insert') => 'insert',
            str_starts_with($sql, 'update') => 'update',
            str_starts_with($sql, 'delete') => 'delete',
            default => null,
        };
    }

    private static function isThePlainRead(string $sql): bool
    {
        return str_starts_with($sql, 'select') && ! str_contains($sql, '/* ');
    }

    private function payload(string $uuid, ?string $generation = null, int $maxTries = 3): string
    {
        return json_encode(array_filter([
            'uuid' => $uuid,
            'displayName' => ThrowingJobHandler::class,
            'job' => ThrowingJobHandler::class.'@fire',
            'maxTries' => $maxTries,
            'attempts' => 0,
            'data' => [],
            'moonriseFailureGeneration' => $generation,
        ], fn (mixed $value): bool => $value !== null));
    }
}
