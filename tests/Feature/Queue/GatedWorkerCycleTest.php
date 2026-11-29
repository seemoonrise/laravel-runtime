<?php

// Laravel's real Worker running jobs through the protection gate (M3-D15), in this process, with the gate the provider
// registers. At every step of an attempt a checkpoint asks two OTHER processes: is this process's busy flock held
// (probe-busy.php), and can the real DrainCoordinator drop protection now (try-drop.php, no idle grace left)?
// The marker must be held from just before the pop until JobAttempted, whatever the job does: succeed, throw, release,
// call fail() and keep working, throw into a slow release, or run sync children (whose own JobAttempted must not count).
// The outer attempt's JobAttempted alone lets it go; the next pop and process exit are the backstops.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Gate\GateProbe;
use Moonrise\Runtime\Tests\Support\Processes;
use Moonrise\Runtime\Tests\Support\Queue\CheckpointConnector;
use Moonrise\Runtime\Tests\Support\Queue\CheckpointDatabaseQueue;
use Moonrise\Runtime\Tests\Support\Queue\CheckpointJob;
use Moonrise\Runtime\Tests\Support\Queue\SyncChildJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

#[RequiresPhpExtension('posix')]
final class GatedWorkerCycleTest extends TestCase
{
    private string $directory;

    /** @var array<string, array{held: bool, dropped: ?bool}> checkpoint => what the other processes saw, in order */
    private array $seen = [];

    /** @var list<string> */
    private array $savedArgv;

    protected function setUp(): void
    {
        $this->savedArgv = $_SERVER['argv'] ?? [];
        $this->directory = sys_get_temp_dir().'/moonrise-cycle-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $_SERVER['argv'] = ['artisan', 'queue:work', 'checkpoint', '--name=moonrise'];
        putenv('MOONRISE_WORKER_ENTRYPOINT=1');
        putenv("MOONRISE_STATE_PATH={$this->directory}");

        parent::setUp();

        $this->useTheCheckpointQueue();
        $this->recordCheckpoints();
        (new ProtectionGate($this->directory))->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->savedArgv;
        putenv('MOONRISE_WORKER_ENTRYPOINT');
        putenv('MOONRISE_STATE_PATH');
        Worker::popUsing('moonrise', null);
        CheckpointDatabaseQueue::$onPop = null;
        CheckpointDatabaseQueue::$onRelease = null;
        CheckpointJob::$whileWorking = null;
        SyncChildJob::$whileWorking = null;
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    #[TestWith(['succeed'])]
    #[TestWith(['throw'])]
    #[TestWith(['release'])]
    public function the_marker_is_held_from_the_pop_until_job_attempted(string $behaviour): void
    {
        $this->dispatch(new CheckpointJob($behaviour));

        $this->runNextJob();

        foreach (['pop', 'processing', 'working'] as $step) {
            $this->assertSame(['held' => true, 'dropped' => false], $this->seen[$step], "At {$step}, the marker must be held.");
        }

        $this->assertSame(['held' => false, 'dropped' => true], $this->seen['attempted']);
        $this->assertSame('attempted', array_key_last($this->seen));
    }

    #[Test]
    public function work_after_fail_keeps_the_marker_until_the_handler_returns(): void
    {
        $this->dispatch(new CheckpointJob('fail-then-work'));

        $this->runNextJob();

        $this->assertSame(['pop', 'processing', 'failed', 'working', 'attempted'], array_keys($this->seen));
        $this->assertSame(['held' => true, 'dropped' => false], $this->seen['failed']);
        $this->assertSame(['held' => true, 'dropped' => false], $this->seen['working'], 'JobFailed must not let the marker go while the handler still works.');
        $this->assertSame(['held' => false, 'dropped' => true], $this->seen['attempted']);
    }

    #[Test]
    public function a_slow_release_after_an_exception_keeps_the_marker_until_job_attempted(): void
    {
        CheckpointDatabaseQueue::$onRelease = function (): void {
            $this->checkpoint('releasing');
            sleep(2);
            $this->checkpoint('still releasing');
        };
        $this->dispatch(new CheckpointJob('throw'));

        $this->runNextJob();

        $this->assertSame(['pop', 'processing', 'working', 'exception occurred', 'releasing', 'still releasing', 'attempted'], array_keys($this->seen));
        $this->assertSame(['held' => true, 'dropped' => false], $this->seen['exception occurred']);
        $this->assertSame(['held' => true, 'dropped' => false], $this->seen['still releasing'], 'The reservation was still being released.');
        $this->assertSame(['held' => false, 'dropped' => true], $this->seen['attempted']);
    }

    #[Test]
    #[TestWith(['sync-child'])]
    #[TestWith(['sync-chain'])]
    #[TestWith(['sync-batch'])]
    public function a_sync_child_finishing_does_not_end_the_outer_attempt(string $behaviour): void
    {
        $this->dispatch(new CheckpointJob($behaviour));

        $this->runNextJob();

        $childAttempts = array_filter($this->seen, fn (string $step) => str_starts_with($step, 'attempted sync'), ARRAY_FILTER_USE_KEY);
        $this->assertNotSame([], $childAttempts, 'The sync child should have fired its own JobAttempted.');

        foreach ($childAttempts as $step => $seen) {
            $this->assertSame(['held' => true, 'dropped' => false], $seen, "At {$step}, the outer job is still running.");
        }

        $this->assertSame(['held' => true, 'dropped' => false], $this->seen['working'], 'The outer job keeps working after its sync child.');
        $this->assertSame(['held' => false, 'dropped' => true], $this->seen['attempted']);
        $this->assertSame('attempted', array_key_last($this->seen));
    }

    #[Test]
    public function a_missed_job_attempted_is_caught_by_the_next_pop(): void
    {
        $this->app['events']->forget(JobAttempted::class);
        $this->dispatch(new CheckpointJob('succeed'));

        $this->runNextJob();
        $this->assertNotSame([], GateProbe::heldBusyMarkers($this->directory), 'With no JobAttempted, the hold is left behind.');

        (new ProtectionGate($this->directory))->recordProtectedUntil(null);
        $this->runNextJob();
        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory), 'Even a refused pop lets a stale hold go first.');
    }

    private function runNextJob(): void
    {
        $worker = $this->app->make('queue.worker')->setName('moonrise')->setCache($this->app['cache']->driver());
        $options = new WorkerOptions(name: 'moonrise', backoff: 0, memory: 512, timeout: 0, sleep: 0, maxTries: 3);

        event(new WorkerStarting('checkpoint', 'default', $options));
        $worker->runNextJob('checkpoint', 'default', $options);
    }

    private function dispatch(CheckpointJob $job): void
    {
        $this->app['queue']->connection('checkpoint')->push($job);
    }

    private function checkpoint(string $name): void
    {
        $held = GateProbe::heldBusyMarkers($this->directory) !== [];
        $attempt = Processes::run([PHP_BINARY, dirname(__DIR__, 2).'/Support/Gate/try-drop.php', $this->directory], ['PATH' => (string) getenv('PATH')], $this->directory);
        $dropped = json_decode($attempt['stdout'], true)['dropped'] ?? null;

        if ($dropped) {
            (new ProtectionGate($this->directory))->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
        }

        $this->seen[$this->unseen($name)] = ['held' => $held, 'dropped' => $dropped];
    }

    /** A step seen again (a sync chain's second child) gets a number. */
    private function unseen(string $name): string
    {
        for ($key = $name, $count = 2; isset($this->seen[$key]); $count++) {
            $key = "{$name} #{$count}";
        }

        return $key;
    }

    private function recordCheckpoints(): void
    {
        $events = $this->app['events'];
        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->checkpoint($this->named('processing', $event->connectionName)));
        $events->listen(JobFailed::class, fn () => $this->checkpoint('failed'));
        $events->listen(JobExceptionOccurred::class, fn () => $this->checkpoint('exception occurred'));
        $events->listen(JobAttempted::class, fn (JobAttempted $event) => $this->checkpoint($this->named('attempted', $event->connectionName)));
        CheckpointDatabaseQueue::$onPop = fn () => $this->checkpoint('pop');
        CheckpointJob::$whileWorking = fn () => $this->checkpoint('working');
        SyncChildJob::$whileWorking = fn (string $name) => $this->checkpoint("child {$name} working");
    }

    /** The outer job's steps keep their plain names; a sync child's say so ("attempted sync"). */
    private function named(string $step, string $connectionName): string
    {
        return $connectionName === 'checkpoint' ? $step : "{$step} {$connectionName}";
    }

    private function useTheCheckpointQueue(): void
    {
        $this->app->instance(LogLine::class, new LogLine(fopen('php://memory', 'w+')));
        config()->set('cache.default', 'array');
        config()->set('database.connections.worker', ['driver' => 'sqlite', 'database' => $this->directory.'/queue.sqlite', 'prefix' => '']);
        config()->set('queue.connections.checkpoint', ['driver' => 'checkpoint', 'connection' => 'worker', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        config()->set('queue.failed', ['driver' => 'null']);
        config()->set('queue.batching', ['database' => 'worker', 'table' => 'job_batches']);
        touch($this->directory.'/queue.sqlite');
        $this->app['queue']->addConnector('checkpoint', fn () => new CheckpointConnector($this->app['db']));

        Schema::connection('worker')->create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::connection('worker')->create('job_batches', function (Blueprint $table): void {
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
    }
}
