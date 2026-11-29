<?php

// Feature tests for what the provider attaches to queue workers started by bin/moonrise-worker (which exports
// MOONRISE_WORKER_ENTRYPOINT=1): the readiness round trip at Looping, and the job lines. Read from the real
// environment, not config: config:cache ran at container start, before the entrypoint exported it. Elsewhere
// (local development, a plain queue:work) nothing is attached.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Queue\AppsOwnCallQueuedHandler;
use Moonrise\Runtime\Tests\Support\Queue\CrashCountingJob;
use Moonrise\Runtime\Tests\Support\Queue\PayloadJob;
use Moonrise\Runtime\Tests\Support\Queue\RetryUntilJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\Support\Queue\TwoTriesJob;
use Moonrise\Runtime\Tests\Support\RecordingConnector;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class WorkerInstrumentationTest extends TestCase
{
    use RoutesQueues;

    private string $statePath;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        $this->statePath = sys_get_temp_dir().'/moonrise-instrumentation-'.bin2hex(random_bytes(6));
        $this->stream = fopen('php://memory', 'w+');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('MOONRISE_WORKER_ENTRYPOINT');
        exec('rm -rf '.escapeshellarg($this->statePath));

        parent::tearDown();
    }

    #[Test]
    public function under_the_worker_entrypoint_a_loop_proves_readiness_and_jobs_are_logged(): void
    {
        $this->bootWorker(underEntrypoint: true);

        event(new Looping('backend', 'default'));
        event(new JobProcessing('backend', $this->job()));

        $this->assertFileExists($this->statePath.'/consumer-ready');
        rewind($this->stream);
        $this->assertStringContainsString('"moonrise":"job-attempt-started"', (string) stream_get_contents($this->stream));
    }

    #[Test]
    public function outside_it_nothing_is_attached(): void
    {
        $this->bootWorker(underEntrypoint: false);

        event(new Looping('backend', 'default'));
        event(new JobProcessing('backend', $this->job()));

        $this->assertFileDoesNotExist($this->statePath.'/consumer-ready');
        rewind($this->stream);
        $this->assertSame('', stream_get_contents($this->stream));
    }

    #[Test]
    public function a_job_queue_work_fails_before_running_it_logs_only_its_end_saying_it_never_ran(): void
    {
        $this->bootWorker(underEntrypoint: true);
        config()->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
        $this->createQueueTables();
        $this->createFailedJobsTable();
        Queue::connection('database')->push(new TwoTriesJob);
        DB::table('jobs')->update(['attempts' => 2]);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        rewind($this->stream);
        $lines = array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stream)))));
        $this->assertSame([['job-attempt-finished', 'failed', 3, false]], array_map(fn (array $line): array => [$line['moonrise'], $line['outcome'], $line['attempt'], $line['ran']], $lines));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function a_job_that_runs_logs_its_start_and_its_end_as_before(): void
    {
        $this->useTheDatabaseQueue();
        Queue::connection('database')->push(new TwoTriesJob);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame([['job-attempt-started', null, null], ['job-attempt-finished', 'done', null]], array_map(fn (array $line): array => [$line['moonrise'], $line['outcome'] ?? null, $line['ran'] ?? null], $this->linesWritten()));
    }

    #[Test]
    public function past_its_retry_time_by_the_time_laravel_checks_a_delivery_never_runs_and_says_so(): void
    {
        $this->useTheDatabaseQueue();
        Queue::connection('database')->push(new RetryUntilJob(now()->addSeconds(30)->getTimestamp()));
        // Another JobProcessing listener, after Moonrise's, takes long enough that the retry time passes before
        // Laravel's own check: only that check knows the delivery will not run.
        Event::listen(JobProcessing::class, fn () => $this->travel(60)->seconds());

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame([['job-attempt-finished', 'failed', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['outcome'] ?? null, $line['ran'] ?? null], $this->linesWritten()));
    }

    #[Test]
    public function a_crash_counted_as_an_exception_fails_the_next_delivery_without_running_it(): void
    {
        if (! class_exists(CountCrashesAsExceptions::class)) {
            $this->markTestSkipped('Laravel 12 has no countCrashesAsExceptions.');
        }

        $this->useTheDatabaseQueue();
        Queue::connection('database')->push(new CrashCountingJob);
        $uuid = json_decode((string) DB::table('jobs')->value('payload'), true)['uuid'];
        // The previous delivery crashed: its marker never came off.
        Cache::add("job-processing:{$uuid}", true, now()->addDay());

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame([['job-attempt-finished', 'failed', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['outcome'] ?? null, $line['ran'] ?? null], $this->linesWritten()));
    }

    #[Test]
    public function where_the_app_binds_its_own_handler_after_moonrise_a_class_job_still_logs_its_start(): void
    {
        $this->useTheDatabaseQueue();
        // An app provider booting after Moonrise's replaces the handler Moonrise installed.
        $this->app->bind(CallQueuedHandler::class, AppsOwnCallQueuedHandler::class);
        Queue::connection('database')->push(new TwoTriesJob);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame([['job-attempt-started', null, null], ['job-attempt-finished', 'done', null]], array_map(fn (array $line): array => [$line['moonrise'], $line['outcome'] ?? null, $line['ran'] ?? null], $this->linesWritten()));
    }

    private function useTheDatabaseQueue(): void
    {
        $this->bootWorker(underEntrypoint: true);
        config()->set('cache.default', 'array');
        config()->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
        $this->createQueueTables();
        $this->createFailedJobsTable();
    }

    /** @return list<array<string, mixed>> */
    private function linesWritten(): array
    {
        rewind($this->stream);

        return array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stream)))));
    }

    private function bootWorker(bool $underEntrypoint): void
    {
        putenv($underEntrypoint ? 'MOONRISE_WORKER_ENTRYPOINT=1' : 'MOONRISE_WORKER_ENTRYPOINT');
        $this->refreshApplication();

        config()->set('moonrise.drain.state_path', $this->statePath);
        config()->set('queue.connections.backend', ['driver' => 'recording']);
        $this->app['queue']->addConnector('recording', fn () => new RecordingConnector);
        $this->app->instance(LogLine::class, new LogLine($this->stream));
    }

    /** A raw job with a handler of its own: its start line is written at JobProcessing (a class job's waits until it runs). */
    private function job(): PayloadJob
    {
        return new PayloadJob($this->app, json_encode(['uuid' => 'u-1', 'displayName' => 'App\\Jobs\\X', 'job' => 'App\\Queue\\RawHandler@fire']), 'backend', 'default');
    }
}
