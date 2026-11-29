<?php

// Feature tests for ActivityListener: JobAttempted, which fires last in Worker::process()'s finally, is the ONLY
// event that lets the busy marker go, and only for the job this process's protected pop returned (a sync child's
// JobAttempted, fired by SyncQueue while the outer job still runs, must not); WorkerStarting checks by reflection that the pop callback registered for the
// worker's own name is Moonrise's, and stops the worker otherwise, so an app's popUsing cannot silently disable it.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Queue\ActivityListener;
use Moonrise\Runtime\Queue\Exceptions\PopCallbackNotMoonrises;
use Moonrise\Runtime\Queue\ProtectedPop;
use Moonrise\Runtime\Queue\WorkHint;
use Moonrise\Runtime\Tests\Support\Queue\PayloadJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ActivityListenerTest extends TestCase
{
    private string $directory;

    private ProtectionGate $gate;

    private ProtectedPop $pop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/moonrise-activity-'.bin2hex(random_bytes(6));
        $this->gate = new ProtectionGate($this->directory);
        $this->pop = new ProtectedPop($this->gate, new WorkHint(60), $this->app['queue'], 5, 'database');
    }

    protected function tearDown(): void
    {
        Worker::popUsing('moonrise', null);
        Worker::popUsing('thumbnails-pool', null);
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function the_popped_jobs_job_attempted_lets_the_busy_marker_go_and_counts_as_activity(): void
    {
        $job = $this->popped();

        $this->listener()->jobAttempted(new JobAttempted('database', $job));

        $this->assertFalse($this->gate->holdsBusyMarker());
        $this->assertNotNull($this->gate->lastActivity());
    }

    #[Test]
    public function a_sync_childs_job_attempted_keeps_the_marker(): void
    {
        $this->popped();
        $child = new SyncJob($this->app, json_encode(['uuid' => 'child', 'displayName' => 'Child', 'job' => 'X']), 'sync', 'default');

        $this->listener()->jobAttempted(new JobAttempted('sync', $child));

        $this->assertTrue($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function another_job_on_the_same_connection_keeps_the_marker(): void
    {
        $this->popped();

        $this->listener()->jobAttempted(new JobAttempted('database', $this->job(id: 'another-job')));

        $this->assertTrue($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function the_same_job_id_on_another_connection_keeps_the_marker(): void
    {
        $this->popped();

        $this->listener()->jobAttempted(new JobAttempted('redis', $this->job(connection: 'redis')));

        $this->assertTrue($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function the_popped_job_rebuilt_as_another_object_still_counts(): void
    {
        $this->popped();

        $this->listener()->jobAttempted(new JobAttempted('database', $this->job()));

        $this->assertFalse($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function with_nothing_popped_job_attempted_changes_nothing(): void
    {
        $this->gate->takeBusyMarker();

        $this->listener()->jobAttempted(new JobAttempted('database', $this->job()));

        $this->assertTrue($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function no_earlier_job_event_lets_it_go(): void
    {
        $this->gate->takeBusyMarker();
        $listener = $this->listener();
        $events = $this->app['events'];
        $listener->subscribe($events);

        $events->dispatch(new JobProcessed('database', $this->job()));
        $events->dispatch(new JobFailed('database', $this->job(), new \RuntimeException('failed on purpose')));
        $events->dispatch(new JobExceptionOccurred('database', $this->job(), new \RuntimeException('thrown')));

        $this->assertTrue($this->gate->holdsBusyMarker());
    }

    #[Test]
    public function a_worker_running_moonrises_callback_under_its_name_starts_and_learns_its_connection(): void
    {
        Worker::popUsing('thumbnails-pool', $this->pop);

        $this->listener()->workerStarting(new WorkerStarting('redis', 'thumbnails', new WorkerOptions(name: 'thumbnails-pool')));

        $this->assertSame('redis', (fn () => $this->connectionName)->call($this->pop));
    }

    #[Test]
    public function an_apps_own_pop_callback_under_the_same_name_stops_the_worker(): void
    {
        Worker::popUsing('moonrise', fn ($pop, $queue) => $pop($queue));

        $this->expectException(PopCallbackNotMoonrises::class);
        $this->expectExceptionMessage('moonrise');

        $this->listener()->workerStarting(new WorkerStarting('database', 'default', new WorkerOptions(name: 'moonrise')));
    }

    #[Test]
    public function a_worker_whose_name_has_no_callback_stops_too(): void
    {
        Worker::popUsing('moonrise', $this->pop);

        $this->expectException(PopCallbackNotMoonrises::class);
        $this->expectExceptionMessage('other-name');

        $this->listener()->workerStarting(new WorkerStarting('database', 'default', new WorkerOptions(name: 'other-name')));
    }

    private function listener(): ActivityListener
    {
        return new ActivityListener($this->gate, $this->pop);
    }

    /** Pops a job through the protected pop, as the worker would, and returns it (the marker is now held). */
    private function popped(): PayloadJob
    {
        $this->gate->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
        $job = $this->job();
        ($this->pop)(fn () => $job, 'default');
        $this->assertTrue($this->gate->holdsBusyMarker());

        return $job;
    }

    private function job(string $id = 'job-17', string $connection = 'database'): PayloadJob
    {
        return new PayloadJob($this->app, json_encode(['uuid' => 'u-1', 'displayName' => 'X', 'job' => 'X']), $connection, 'default', jobId: $id);
    }
}
