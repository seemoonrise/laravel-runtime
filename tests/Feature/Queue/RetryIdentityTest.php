<?php

// Feature tests for M5-D6's retry identity, through real queue:work workers on Redis and on the database driver, for both `moonrise:failed-jobs retry` and Laravel's own `queue:retry` (which Moonrise's subclass replaces while the generation-aware store is bound). A retried job keeps its uuid and gets a new generation; when it fails again between the retry's push and its forget, its own failure replaces the row, and the forget, finding a newer generation, leaves it. Batches: fail, retry, succeed leaves the batch with no failed ids; fail, retry, fail leaves exactly one.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Queue\FlakyBatchedJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class RetryIdentityTest extends TestCase
{
    use RoutesQueues;

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->createFailedJobsTable();
        FlakyBatchedJob::$failuresLeft = 0;
    }

    protected function tearDown(): void
    {
        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = null;
        $this->forgetRedisKeys();

        parent::tearDown();
    }

    /** @return array<string, array{string, string, list<string>}> transport connection, its queue, the retry command */
    public static function transportsAndCommands(): array
    {
        return [
            'database, moonrise:failed-jobs retry' => ['database', 'reports-db', ['moonrise:failed-jobs', 'retry']],
            'database, queue:retry' => ['database', 'reports-db', ['queue:retry']],
            'redis, moonrise:failed-jobs retry' => ['redis', 'default', ['moonrise:failed-jobs', 'retry']],
            'redis, queue:retry' => ['redis', 'default', ['queue:retry']],
        ];
    }

    #[Test]
    #[DataProvider('transportsAndCommands')]
    public function a_retry_that_fails_before_its_forget_keeps_its_own_failure(string $connection, string $queue, array $command): void
    {
        if ($connection === 'redis') {
            $this->requireRedis();
        }

        Queue::connection($connection)->pushRaw(self::failingPayload('job-1'), $queue);
        $this->work($connection, $queue);
        $this->assertNull(GenerationAwareFailedJobProvider::generationOf($this->failedRows()[0]['payload']), 'The first failure, before any retry.');

        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = fn () => $this->work($connection, $queue);
        $this->assertSame(0, $this->runRetry($command, 'job-1'));

        $rows = $this->failedRows();
        $this->assertCount(1, $rows, 'The retry\'s own failure is kept.');
        $this->assertSame('job-1', $rows[0]['uuid']);
        $this->assertNotNull(GenerationAwareFailedJobProvider::generationOf($rows[0]['payload']), 'It is the retry\'s failure, of the new generation.');
    }

    #[Test]
    #[DataProvider('transportsAndCommands')]
    public function a_retry_that_succeeds_leaves_no_failure(string $connection, string $queue, array $command): void
    {
        if ($connection === 'redis') {
            $this->requireRedis();
        }

        Queue::connection($connection)->pushRaw(self::failingPayload('job-1'), $queue);
        $this->work($connection, $queue);

        $this->assertSame(0, $this->runRetry($command, 'job-1'));

        $this->assertSame([], $this->failedRows());
    }

    #[Test]
    public function fail_retry_succeed_leaves_the_batch_with_no_failed_ids(): void
    {
        FlakyBatchedJob::$failuresLeft = 1;
        $batch = Bus::batch([new FlakyBatchedJob])->allowFailures()->onQueue('reports')->dispatch();
        $this->work('database', 'reports-db');
        $uuid = $this->failedRows()[0]['uuid'];

        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => [$uuid], '--json' => true]));
        $this->work('database', 'reports-db');

        $this->assertSame([], json_decode((string) DB::table('job_batches')->where('id', $batch->id)->value('failed_job_ids'), true));
        $this->assertSame([], $this->failedRows());
    }

    #[Test]
    public function fail_retry_fail_leaves_exactly_one_failure_in_the_batch(): void
    {
        FlakyBatchedJob::$failuresLeft = 2;
        $batch = Bus::batch([new FlakyBatchedJob])->allowFailures()->onQueue('reports')->dispatch();
        $this->work('database', 'reports-db');
        $uuid = $this->failedRows()[0]['uuid'];

        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => [$uuid], '--json' => true]));
        $this->work('database', 'reports-db');

        $row = DB::table('job_batches')->where('id', $batch->id)->first();
        $this->assertSame([$uuid], json_decode((string) $row->failed_job_ids, true));
        $this->assertSame(1, (int) $row->failed_jobs);
        $this->assertCount(1, $this->failedRows());
    }

    private function work(string $connection, string $queue): void
    {
        Artisan::call('queue:work', ['connection' => $connection, '--queue' => $queue, '--once' => true, '--tries' => 1]);
    }

    /** @param list<string> $command */
    private function runRetry(array $command, string $uuid): int
    {
        return $command[0] === 'queue:retry'
            ? Artisan::call('queue:retry', ['id' => [$uuid]])
            : Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => [$uuid], '--json' => true]);
    }
}
