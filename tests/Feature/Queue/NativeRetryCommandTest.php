<?php

// Feature tests for Laravel's own `queue:retry` under Moonrise: while the generation-aware store is the bound queue.failer, Moonrise's subclass of Laravel's RetryCommand replaces it, changing only two things: the pushed payload gets a new moonriseFailureGeneration, and the old row is forgotten only while it still holds the old generation. Everything else behaves as Laravel ships it: ids, "all", --queue and --range, the JobRetryRequested event, the reset attempts and the messages. With any other store, Laravel's command is left alone.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Queue\Console\RetryCommand as LaravelRetryCommand;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Moonrise\Runtime\Console\RetryCommand;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class NativeRetryCommandTest extends TestCase
{
    use RoutesQueues;

    /** @var array<string, string> a #[DefineEnvironment] method (which runs first) may change it */
    private array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
        $app['config']->set('queue.failed', $this->failedJobStore);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->createFailedJobsTable();
    }

    #[Test]
    public function with_the_generation_aware_store_queue_retry_is_moonrises_subclass_of_laravels(): void
    {
        $command = Artisan::all()['queue:retry'];

        $this->assertInstanceOf(RetryCommand::class, $command);
        $this->assertInstanceOf(LaravelRetryCommand::class, $command);
    }

    #[Test]
    #[DefineEnvironment('usePlainDatabaseStore')]
    public function with_another_store_laravels_command_is_left_alone(): void
    {
        $this->assertNotInstanceOf(RetryCommand::class, Artisan::all()['queue:retry']);
    }

    #[Test]
    public function the_named_ids_are_retried_with_a_new_generation_their_attempts_reset_and_forgotten(): void
    {
        $this->record('job-1', 'reports-db', ['attempts' => 3]);
        $this->record('job-2', 'reports-db');
        $this->record('job-3', 'reports-db');

        $this->assertSame(0, Artisan::call('queue:retry', ['id' => ['job-1', 'job-3']]));

        $pushed = $this->databasePayloads('reports-db');
        $this->assertSame(['job-1', 'job-3'], array_column($pushed, 'uuid'));
        $this->assertSame([0, 0], array_column($pushed, 'attempts'));
        $this->assertCount(2, array_filter(array_column($pushed, GenerationAwareFailedJobProvider::GENERATION)));
        $this->assertSame(['job-2'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function all_retries_every_failure(): void
    {
        $this->record('job-1', 'reports-db');
        $this->record('job-2', 'other-db');

        $this->assertSame(0, Artisan::call('queue:retry', ['id' => ['all']]));

        $this->assertCount(1, $this->databasePayloads('reports-db'));
        $this->assertCount(1, $this->databasePayloads('other-db'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function queue_retries_only_that_queues_failures(): void
    {
        $this->record('job-1', 'reports-db');
        $this->record('job-2', 'other-db');

        $this->assertSame(0, Artisan::call('queue:retry', ['--queue' => 'other-db']));

        $this->assertSame([], $this->databasePayloads('reports-db'));
        $this->assertCount(1, $this->databasePayloads('other-db'));
        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function range_means_what_it_means_to_laravel_on_a_uuid_store(): void
    {
        $this->record('job-1', 'reports-db');

        Artisan::call('queue:retry', ['--range' => ['1-2']]);

        $this->assertStringContainsString('Unable to find failed job with ID [1]', (string) Artisan::output());
        $this->assertSame([], $this->databasePayloads('reports-db'));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function an_unknown_id_is_reported_as_laravel_reports_it(): void
    {
        Artisan::call('queue:retry', ['id' => ['missing']]);

        $this->assertStringContainsString('Unable to find failed job with ID [missing]', (string) Artisan::output());
    }

    #[Test]
    public function job_retry_requested_is_raised_once_per_job(): void
    {
        Event::fake([JobRetryRequested::class]);
        $this->record('job-1', 'reports-db');
        $this->record('job-2', 'reports-db');

        Artisan::call('queue:retry', ['id' => ['job-1', 'job-2']]);

        Event::assertDispatchedTimes(JobRetryRequested::class, 2);
        Event::assertDispatched(JobRetryRequested::class, fn (JobRetryRequested $event): bool => $event->job->id === 'job-1');
    }

    #[Test]
    public function a_queue_retry_run_inside_another_keeps_the_outer_ones_forget_conditional(): void
    {
        $this->record('job-1', 'reports-db');
        $this->record('job-2', 'reports-db');
        $nested = false;
        Event::listen(JobRetryRequested::class, function (JobRetryRequested $event) use (&$nested): void {
            if ($event->job->id === 'job-1' && ! $nested) {
                $nested = true;
                Artisan::call('queue:retry', ['id' => ['job-2']]);
            }
        });
        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = function (string $uuid): void {
            if ($uuid === 'job-1') {
                $pushed = DB::table('jobs')->get()->map(fn (object $row): array => json_decode($row->payload, true))->firstWhere('uuid', 'job-1');
                $this->app['queue.failer']->log('database', 'reports-db', json_encode($pushed), new RuntimeException('The retry failed again.'));
            }
        };

        try {
            Artisan::call('queue:retry', ['id' => ['job-1']]);
        } finally {
            GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = null;
        }

        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all(), 'job-2 was retried and forgotten; job-1\'s new failure is kept.');
    }

    #[Test]
    public function an_inner_retry_of_the_same_uuid_never_rewrites_what_the_outer_one_retried(): void
    {
        config()->set('queue.connections.broken', ['driver' => 'sqs', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-2', 'prefix' => 'https://sqs.us-east-2.amazonaws.com/1', 'queue' => 'x', 'handler' => fn () => throw new RuntimeException('down')]);
        $this->record('job-1', 'reports-db');
        $inner = false;
        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = function (string $uuid) use (&$inner): void {
            if ($inner) {
                return;
            }

            $inner = true;
            $pushed = DB::table('jobs')->get()->map(fn (object $row): array => json_decode($row->payload, true))->firstWhere('uuid', 'job-1');
            $this->app['queue.failer']->log('broken', 'nowhere', json_encode($pushed), new RuntimeException('The retry failed again.'));

            try {
                Artisan::call('queue:retry', ['id' => ['job-1']]);
                $this->fail('The inner retry\'s enqueue was to fail.');
            } catch (RuntimeException $down) {
                $this->assertSame('down', $down->getMessage());
            }
        };

        try {
            Artisan::call('queue:retry', ['id' => ['job-1']]);
        } finally {
            GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = null;
        }

        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all(), 'The outer retry\'s own failure is kept.');
    }

    protected function usePlainDatabaseStore($app): void
    {
        $this->failedJobStore = ['driver' => 'database', 'database' => 'testing', 'table' => 'failed_jobs'];
    }

    /** @param array<string, mixed> $payload */
    private function record(string $uuid, string $queue, array $payload = []): void
    {
        $this->app['queue.failer']->log('database', $queue, self::failingPayload($uuid, $payload), new RuntimeException('It failed'));
    }
}
