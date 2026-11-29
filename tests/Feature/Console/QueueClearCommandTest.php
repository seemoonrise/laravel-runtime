<?php

// Feature tests for `moonrise:queue-clear` (R-MD-5): before any worker of a release starts on a restored database or
// cache, it empties the queue the snapshot brought along, on that store only: every row of each database queue
// connection's table and of the batches table, each Redis queue named (its delayed and reserved jobs too), counted, with
// failed_jobs kept and counted; it refuses, deleting nothing, when a connection's jobs do not live on the named store.

namespace Moonrise\Runtime\Tests\Feature\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\RedisServer;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class QueueClearCommandTest extends TestCase
{
    /** @var resource */
    private mixed $log;

    private string $directory;

    private string $redisPrefix = '';

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-queue-clear-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        touch($this->directory.'/restored.sqlite');
        touch($this->directory.'/source.sqlite');
        $this->redisPrefix = 'moonrise-test-'.bin2hex(random_bytes(6)).':';
        $redisDatabase = (int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13);

        $config = $app['config'];
        // The app's default connection points at the restored database, as DB_* do once it is the default; the named
        // binding is that same database, and "source" is another one.
        $config->set('database.default', 'mysql');
        $config->set('database.connections.mysql', ['driver' => 'sqlite', 'database' => $this->directory.'/restored.sqlite', 'prefix' => '']);
        $config->set('database.connections.database-restored', ['driver' => 'sqlite', 'database' => $this->directory.'/restored.sqlite', 'prefix' => '']);
        $config->set('database.connections.source', ['driver' => 'sqlite', 'database' => $this->directory.'/source.sqlite', 'prefix' => '']);
        $config->set('queue.connections.leads-database', ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'leads']);
        $config->set('queue.connections.reports-database', ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'reports']);
        $config->set('queue.connections.elsewhere', ['driver' => 'database', 'connection' => 'source', 'table' => 'jobs', 'queue' => 'default']);
        $config->set('queue.connections.sqs', ['driver' => 'sqs', 'queue' => 'default']);
        $config->set('queue.batching', ['database' => 'mysql', 'table' => 'job_batches']);
        $config->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs']);

        $config->set('database.redis.client', 'phpredis');
        $config->set('database.redis.options', ['prefix' => $this->redisPrefix]);
        $config->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 6379, 'database' => $redisDatabase]);
        $config->set('database.redis.cache-restored', ['url' => "redis://127.0.0.1:6379/{$redisDatabase}"]);
        $config->set('database.redis.other', ['host' => '127.0.0.1', 'port' => 6379, 'database' => $redisDatabase + 1]);
        $config->set('queue.connections.redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null]);
        $config->set('queue.connections.redis-other', ['driver' => 'redis', 'connection' => 'other', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['mysql', 'source'] as $connection) {
            $this->createQueueTables($connection);
        }

        $this->log = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->log));
    }

    protected function tearDown(): void
    {
        if ($this->redisPrefix !== '' && RedisServer::isAvailable()) {
            $redis = new \Redis;
            $redis->connect('127.0.0.1', 6379, 0.5);
            foreach ([0, 1] as $offset) {
                $redis->select((int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13) + $offset);

                foreach ($redis->keys($this->redisPrefix.'*') ?: [] as $key) {
                    $redis->del($key);
                }
            }
        }

        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function it_empties_the_jobs_of_the_restored_database_and_keeps_its_failed_jobs(): void
    {
        $this->seedQueue('mysql', jobs: 3, batches: 2, failed: 4);
        $this->seedQueue('source', jobs: 5, batches: 1, failed: 1);

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database']])->assertExitCode(0);

        $this->assertSame([0, 2, 4], $this->counts('mysql'), 'every job the snapshot held is gone; batches no deleted job belonged to, and failed jobs, stay');
        $this->assertSame([5, 1, 1], $this->counts('source'), 'another database is never touched');
        $this->assertSame([['moonrise' => 'queue-clear', 'resource' => 'database-restored', 'outcome' => 'cleared', 'connections' => 'leads-database', 'jobs' => 3, 'batches' => 0, 'jobsUnreadable' => 0, 'failedKept' => 4, 'oldResource' => null, 'oldPending' => null]], $this->lines());
    }

    /**
     * R6: a batch is removed only when it is not finished and a job this clear deleted belonged to it (read from the
     * job's own command); a finished batch is history, and a job whose command is encrypted cannot say its batch, so
     * that batch stays (counted as unreadable).
     */
    #[Test]
    public function only_the_unfinished_batches_whose_jobs_it_deleted_are_removed(): void
    {
        $batches = DB::connection('mysql')->table('job_batches');
        foreach (['unfinished' => null, 'finished' => time(), 'untouched' => null, 'behind-encryption' => null] as $id => $finishedAt) {
            $batches->insert(['id' => $id, 'name' => 'b', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => time(), 'finished_at' => $finishedAt]);
        }
        DB::connection('mysql')->table('jobs')->insert([$this->batchedJob('unfinished'), $this->batchedJob('finished'), $this->job('leads'), [...$this->job('leads'), 'payload' => json_encode(['data' => ['commandName' => 'App\\Jobs\\Secret', 'command' => 'eyJpdiI6ImJlaGluZC1lbmNyeXB0aW9uIn0=']])]]);

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database']])->assertExitCode(0);

        $this->assertSame(['behind-encryption', 'finished', 'untouched'], DB::connection('mysql')->table('job_batches')->orderBy('id')->pluck('id')->all());
        $this->assertSame([4, 1, 1], [$this->lines()[0]['jobs'], $this->lines()[0]['batches'], $this->lines()[0]['jobsUnreadable']]);
    }

    /**
     * R8: the jobs still queued on the old default are counted, never touched: once the queue moves no worker drains
     * them. A workload without a binding for it cannot count them (null).
     */
    #[Test]
    public function it_counts_the_jobs_still_queued_on_the_old_default_without_touching_them(): void
    {
        $this->seedQueue('source', jobs: 5, batches: 1, failed: 0);

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database'], '--old' => 'source'])->assertExitCode(0);
        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database'], '--old' => 'database-gone'])->assertExitCode(0);

        $this->assertSame([5, 1, 0], $this->counts('source'));
        $this->assertSame([['source', 5], ['database-gone', null]], array_map(fn (array $line): array => [$line['oldResource'], $line['oldPending']], $this->lines()));
    }

    #[Test]
    public function the_whole_table_is_emptied_once_whatever_queue_names_its_rows_hold(): void
    {
        $this->seedQueue('mysql', jobs: 2, batches: 0, failed: 0);
        DB::connection('mysql')->table('jobs')->insert($this->job('emails'));

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database', 'reports-database']])->assertExitCode(0);

        $this->assertSame([0, 0, 0], $this->counts('mysql'));
        $this->assertSame(3, $this->lines()[0]['jobs'], 'two connections on one table: its rows counted once');
        $this->assertSame('leads-database,reports-database', $this->lines()[0]['connections']);
    }

    #[Test]
    public function a_restored_database_without_queue_tables_has_nothing_to_empty(): void
    {
        foreach (['jobs', 'job_batches', 'failed_jobs'] as $table) {
            DB::connection('mysql')->getSchemaBuilder()->drop($table);
        }

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database']])->assertExitCode(0);

        $this->assertSame(['jobs' => 0, 'batches' => 0, 'failedKept' => 0], array_intersect_key($this->lines()[0], array_flip(['jobs', 'batches', 'failedKept'])));
    }

    #[Test]
    public function batches_kept_on_another_database_are_not_the_restored_databases_to_empty(): void
    {
        $this->app['config']->set('queue.batching', ['database' => 'source', 'table' => 'job_batches']);
        $this->app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'source', 'table' => 'failed_jobs']);
        $this->seedQueue('mysql', jobs: 1, batches: 1, failed: 0);
        $this->seedQueue('source', jobs: 0, batches: 2, failed: 1);

        $this->artisan('moonrise:queue-clear', ['resource' => 'database-restored', '--connection' => ['leads-database']])->assertExitCode(0);

        $this->assertSame([0, 1, 0], $this->counts('mysql'), 'the batches table the app uses is elsewhere: this one is left alone');
        $this->assertSame([0, 2, 1], $this->counts('source'));
        $this->assertSame([null, null], [$this->lines()[0]['batches'], $this->lines()[0]['failedKept']]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusals(): array
    {
        return [
            'jobs on another database' => [['resource' => 'database-restored', '--connection' => ['leads-database', 'elsewhere']], 'the queue connection elsewhere keeps its jobs on the database connection source, which is not database-restored'],
            'no binding for the store' => [['resource' => 'database-missing', '--connection' => ['leads-database']], 'this workload has no binding for database-missing'],
            'an unknown connection' => [['resource' => 'database-restored', '--connection' => ['nowhere']], 'the app has no queue connection nowhere'],
            'an SQS connection' => [['resource' => 'database-restored', '--connection' => ['sqs']], 'the queue connection sqs uses the sqs driver: only database and redis queues are emptied'],
            'no connection' => [['resource' => 'database-restored'], 'name at least one queue connection'],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function it_refuses_and_deletes_nothing_unless_every_connection_keeps_its_jobs_on_the_named_store(array $arguments, string $reason): void
    {
        $this->seedQueue('mysql', jobs: 2, batches: 1, failed: 0);
        $this->seedQueue('source', jobs: 2, batches: 1, failed: 0);

        $this->artisan('moonrise:queue-clear', $arguments)->assertExitCode(78);

        $this->assertSame([2, 1, 0], $this->counts('mysql'), 'nothing deleted');
        $this->assertSame([2, 1, 0], $this->counts('source'));
        $this->assertSame('refused', $this->lines()[0]['outcome']);
        $this->assertSame($reason, $this->lines()[0]['reason']);
    }

    #[Test]
    public function on_a_restored_cache_it_empties_each_named_redis_queue_with_its_delayed_and_reserved_jobs(): void
    {
        $this->requireRedis();
        $redis = Redis::connection('default');
        $redis->rpush('queues:default', 'a', 'b');
        $redis->zadd('queues:default:delayed', 1, 'c');
        $redis->zadd('queues:default:reserved', 1, 'd');
        $redis->rpush('queues:emails', 'e');
        $redis->rpush('queues:untouched', 'f');
        $redis->set('cache-entry', 'kept');

        $this->artisan('moonrise:queue-clear', ['resource' => 'cache-restored', '--connection' => ['redis'], '--queue' => ['emails']])->assertExitCode(0);

        $this->assertSame([0, 0, 0, 0, 1], [$redis->llen('queues:default'), $redis->zcard('queues:default:delayed'), $redis->zcard('queues:default:reserved'), $redis->llen('queues:emails'), $redis->llen('queues:untouched')]);
        $this->assertSame('kept', $redis->get('cache-entry'), 'only queues are emptied');
        $this->assertSame(['moonrise' => 'queue-clear', 'resource' => 'cache-restored', 'outcome' => 'cleared', 'connections' => 'redis', 'jobs' => 5, 'batches' => null, 'jobsUnreadable' => null, 'failedKept' => null, 'oldResource' => null, 'oldPending' => null], $this->lines()[0]);
    }

    #[Test]
    public function on_a_restored_cache_it_counts_the_old_defaults_queued_jobs(): void
    {
        $this->requireRedis();
        Redis::connection('other')->rpush('queues:default', 'a', 'b');
        Redis::connection('other')->zadd('queues:default:delayed', 1, 'c');

        $this->artisan('moonrise:queue-clear', ['resource' => 'cache-restored', '--connection' => ['redis'], '--old' => 'other'])->assertExitCode(0);

        $this->assertSame(3, $this->lines()[0]['oldPending']);
        $this->assertSame(2, Redis::connection('other')->llen('queues:default'), 'counted, never touched');
    }

    #[Test]
    public function it_refuses_a_redis_connection_on_another_server_or_database(): void
    {
        $this->requireRedis();
        Redis::connection('default')->rpush('queues:default', 'a');

        $this->artisan('moonrise:queue-clear', ['resource' => 'cache-restored', '--connection' => ['redis', 'redis-other']])->assertExitCode(78);

        $this->assertSame(1, Redis::connection('default')->llen('queues:default'), 'nothing deleted');
        $this->assertSame('the queue connection redis-other keeps its jobs on the Redis connection other, which is not cache-restored', $this->lines()[0]['reason']);
    }

    private function requireRedis(): void
    {
        if (! RedisServer::isAvailable()) {
            $this->markTestSkipped('Needs the local Redis at 127.0.0.1:6379.');
        }
    }

    private function createQueueTables(string $connection): void
    {
        $schema = DB::connection($connection)->getSchemaBuilder();
        $schema->create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $schema->create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
        $schema->create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    private function seedQueue(string $connection, int $jobs, int $batches, int $failed): void
    {
        $database = DB::connection($connection);

        for ($i = 0; $i < $jobs; $i++) {
            $database->table('jobs')->insert($this->job('leads'));
        }

        for ($i = 0; $i < $batches; $i++) {
            $database->table('job_batches')->insert(['id' => bin2hex(random_bytes(8)), 'name' => 'b', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => time()]);
        }

        for ($i = 0; $i < $failed; $i++) {
            $database->table('failed_jobs')->insert(['uuid' => bin2hex(random_bytes(8)), 'connection' => 'leads-database', 'queue' => 'leads', 'payload' => '{}', 'exception' => 'x']);
        }
    }

    /**
     * A job of a batch, its command serialized as Laravel's Batchable leaves it (a public batchId).
     *
     * @return array<string, mixed>
     */
    private function batchedJob(string $batchId): array
    {
        $command = new \stdClass;
        $command->batchId = $batchId;

        return [...$this->job('leads'), 'payload' => json_encode(['data' => ['commandName' => 'App\\Jobs\\Lead', 'command' => serialize($command)]])];
    }

    /**
     * @return array<string, mixed>
     */
    private function job(string $queue): array
    {
        return ['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
    }

    /**
     * @return array{int, int, int} jobs, batches and failed jobs
     */
    private function counts(string $connection): array
    {
        $database = DB::connection($connection);

        return [$database->table('jobs')->count(), $database->table('job_batches')->count(), $database->table('failed_jobs')->count()];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        rewind($this->log);

        return array_values(array_map(fn (string $line): array => json_decode($line, true), array_filter(explode("\n", (string) stream_get_contents($this->log)))));
    }
}
