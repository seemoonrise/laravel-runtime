<?php

// Feature tests for the package's batch repository against Laravel's own DatabaseBatchRepository: one scenario table, run through real queue:work deliveries, a redelivered failure and queue:retry-batch, counting every callback each repository fires. A first failure and a success fire exactly what Laravel fires. A failure of a job its batch already counted (a redelivery, or a retried job that fails again) fires nothing and leaves the counts as they stand; Laravel's own counts it again, which keeps catch and finally from repeating but repeats progress and failure. Every Batch the package's repository hands out is the package's, however it was reached.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchFactory;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Moonrise\Runtime\Queue\IdempotentBatch;
use Moonrise\Runtime\Queue\IdempotentBatchRepository;
use Moonrise\Runtime\Tests\Support\Queue\BatchCallbackTally;
use Moonrise\Runtime\Tests\Support\Queue\BatchedProbeJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\Support\Queue\ScriptedBatchedJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class BatchCallbackParityTest extends TestCase
{
    use RoutesQueues;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.batching', ['database' => 'testing', 'table' => 'job_batches']);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->createFailedJobsTable();
        ScriptedBatchedJob::$failuresLeft = [];
        ScriptedBatchedJob::$batchClassesSeen = [];
        BatchCallbackTally::start();
    }

    /**
     * Batch [failing, succeeding] on the database queue, run one delivery at a time with one try. Steps:
     *   - natural: both jobs run once;
     *   - again: the failing job's failure is recorded once more, as a redelivered failure is;
     *   - retry: queue:retry-batch, then the retried job runs.
     * The tallies after each step are [cancel, progress, failure, catch, then, finally], for Laravel's own repository
     * and for the package's. They differ only where Laravel counts a failure its batch already counted.
     *
     * @return array<string, array{bool, int, list<string>, list<array{int, int, int, int, int, int}>, list<array{int, int, int, int, int, int}>}>
     */
    public static function scenarios(): array
    {
        return [
            'failures allowed, delivered again, retried and failing again' => [
                true, 99, ['natural', 'again', 'retry'],
                [[0, 2, 1, 1, 0, 1], [0, 3, 2, 1, 0, 1], [0, 4, 3, 1, 0, 1]],
                [[0, 2, 1, 1, 0, 1], [0, 2, 1, 1, 0, 1], [0, 2, 1, 1, 0, 1]],
            ],
            'failures allowed, retried and succeeding' => [
                true, 1, ['natural', 'retry'],
                [[0, 2, 1, 1, 0, 1], [0, 3, 1, 1, 1, 1]],
                [[0, 2, 1, 1, 0, 1], [0, 3, 1, 1, 1, 1]],
            ],
            'failures allowed, delivered again, then retried and succeeding' => [
                true, 1, ['natural', 'again', 'retry'],
                [[0, 2, 1, 1, 0, 1], [0, 3, 2, 1, 0, 1], [0, 4, 2, 1, 1, 1]],
                [[0, 2, 1, 1, 0, 1], [0, 2, 1, 1, 0, 1], [0, 3, 1, 1, 1, 1]],
            ],
            'failures not allowed, delivered again, retried and failing again' => [
                false, 99, ['natural', 'again', 'retry'],
                [[1, 1, 0, 1, 0, 1], [1, 1, 0, 1, 0, 1], [1, 1, 0, 1, 0, 1]],
                [[1, 1, 0, 1, 0, 1], [1, 1, 0, 1, 0, 1], [1, 1, 0, 1, 0, 1]],
            ],
            'failures not allowed, retried and succeeding' => [
                false, 1, ['natural', 'retry'],
                [[1, 1, 0, 1, 0, 1], [1, 2, 0, 1, 1, 1]],
                [[1, 1, 0, 1, 0, 1], [1, 2, 0, 1, 1, 1]],
            ],
        ];
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array{int, int, int, int, int, int}>  $laravels
     * @param  list<array{int, int, int, int, int, int}>  $packages
     */
    #[Test]
    #[DataProvider('scenarios')]
    public function laravels_own_repository_fires_what_the_table_says(bool $allowFailures, int $failures, array $steps, array $laravels, array $packages): void
    {
        $this->useLaravelsOwnRepository();

        $this->assertSame(array_map(BatchCallbackTally::of(...), $laravels), $this->tallies($allowFailures, $failures, $steps));
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array{int, int, int, int, int, int}>  $laravels
     * @param  list<array{int, int, int, int, int, int}>  $packages
     */
    #[Test]
    #[DataProvider('scenarios')]
    public function the_packages_repository_fires_what_the_table_says(bool $allowFailures, int $failures, array $steps, array $laravels, array $packages): void
    {
        $this->assertInstanceOf(IdempotentBatchRepository::class, $this->app->make(BatchRepository::class));

        $this->assertSame(array_map(BatchCallbackTally::of(...), $packages), $this->tallies($allowFailures, $failures, $steps));
    }

    #[Test]
    public function a_failure_delivered_again_leaves_the_batch_row_as_it_stands(): void
    {
        $batch = $this->dispatch(true, 99);
        $this->work(2);
        $before = (array) DB::table('job_batches')->where('id', $batch->id)->first();

        Bus::findBatch($batch->id)->recordFailedJob($this->failedUuid(), new RuntimeException('again'));

        $this->assertSame($before, (array) DB::table('job_batches')->where('id', $batch->id)->first());
        $this->assertSame([1, 1], [(int) $before['pending_jobs'], (int) $before['failed_jobs']]);
    }

    #[Test]
    public function two_deliveries_of_one_failure_through_batches_loaded_before_either_records_fire_once(): void
    {
        $batch = $this->dispatch(true, 99);
        $uuid = $this->queuedUuids()[0];
        $first = Bus::findBatch($batch->id);
        $second = Bus::findBatch($batch->id);

        $first->recordFailedJob($uuid, new RuntimeException('one delivery'));
        $second->recordFailedJob($uuid, new RuntimeException('the other delivery'));

        $this->assertSame([], $second->failedJobIds, 'The second batch was loaded before the first recorded, so only the repository can tell.');
        $this->assertSame(BatchCallbackTally::of([0, 1, 1, 1, 0, 0]), BatchCallbackTally::$counts);
        $row = DB::table('job_batches')->where('id', $batch->id)->first();
        $this->assertSame([2, 1, [$uuid]], [(int) $row->pending_jobs, (int) $row->failed_jobs, json_decode((string) $row->failed_job_ids, true)]);
    }

    #[Test]
    public function every_batch_the_package_hands_out_is_its_own(): void
    {
        $dispatched = $this->dispatch(true, 1);
        $this->work(2);

        $this->assertInstanceOf(IdempotentBatch::class, $dispatched, 'Bus::batch()->dispatch()');
        $this->assertInstanceOf(IdempotentBatch::class, Bus::findBatch($dispatched->id), 'Bus::findBatch()');
        $this->assertInstanceOf(IdempotentBatch::class, (new BatchedProbeJob)->withBatchId($dispatched->id)->batch(), 'a job\'s batch()');
        $this->assertInstanceOf(IdempotentBatch::class, $this->app->make(BatchRepository::class)->get()[0], 'the repository\'s get()');
        $this->assertInstanceOf(IdempotentBatch::class, $dispatched->fresh(), 'a batch\'s fresh()');
        $this->assertSame([IdempotentBatch::class, IdempotentBatch::class], ScriptedBatchedJob::$batchClassesSeen, 'a job\'s batch() inside a real worker');
    }

    /**
     * @param  list<string>  $steps
     * @return list<array{cancel: int, progress: int, failure: int, catch: int, then: int, finally: int}>
     */
    private function tallies(bool $allowFailures, int $failures, array $steps): array
    {
        $batch = $this->dispatch($allowFailures, $failures);
        $tallies = [];

        foreach ($steps as $step) {
            match ($step) {
                'natural' => $this->work(2),
                'again' => Bus::findBatch($batch->id)->recordFailedJob($this->failedUuid(), new RuntimeException('delivered again')),
                'retry' => $this->retryBatch($batch->id),
            };

            $tallies[] = BatchCallbackTally::$counts;
        }

        return $tallies;
    }

    private function dispatch(bool $allowFailures, int $failures): Batch
    {
        ScriptedBatchedJob::$failuresLeft = ['failing' => $failures];
        $pending = Bus::batch([new ScriptedBatchedJob('failing'), new ScriptedBatchedJob('succeeding')])->onConnection('database')->onQueue('default');

        return BatchCallbackTally::on($pending, $allowFailures)->dispatch();
    }

    private function retryBatch(string $batchId): void
    {
        $this->assertSame(0, Artisan::call('queue:retry-batch', ['id' => [$batchId]]));
        $this->work(1);
    }

    private function work(int $deliveries): void
    {
        for ($delivery = 0; $delivery < $deliveries; $delivery++) {
            Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1]);
        }
    }

    private function failedUuid(): string
    {
        return (string) DB::table('failed_jobs')->value('uuid');
    }

    /** @return list<string> the uuids waiting on the database queue, in the order they run */
    private function queuedUuids(): array
    {
        return array_column($this->databasePayloads('default'), 'uuid');
    }

    private function useLaravelsOwnRepository(): void
    {
        $laravels = new DatabaseBatchRepository(new BatchFactory($this->app['queue']), $this->app['db']->connection('testing'), 'job_batches');
        $this->app->instance(DatabaseBatchRepository::class, $laravels);
        $this->app->instance(BatchRepository::class, $laravels);
    }
}
