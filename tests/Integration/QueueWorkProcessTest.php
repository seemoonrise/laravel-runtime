<?php

// Integration tests with a real worker process (WorkerApp): `moonrise:work` becomes queue:work in place on the
// database driver, and SIGTERM lets the job in hand finish before the worker exits 0.

namespace Moonrise\Runtime\Tests\Integration;

use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class QueueWorkProcessTest extends TestCase
{
    private WorkerApp $app;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
        $this->app->migrate();
    }

    protected function tearDown(): void
    {
        $this->app->destroy();
    }

    #[Test]
    public function a_real_queue_work_finishes_its_job_on_sigterm_and_exits_0(): void
    {
        $this->app->dispatch('long', ['seconds' => '2']);
        $worker = $this->app->startArtisan(['moonrise:work'], $this->queueWork(), groupLeader: true);

        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('long', 'started.1') !== null), $worker->stderr());
        $worker->signal(SIGTERM);

        $this->assertSame(0, $worker->wait(), $worker->stderr());
        $this->assertNotNull($this->app->ledger('long', 'finished.1'), 'The job in hand did not finish after SIGTERM.');
    }

    #[Test]
    public function moonrise_work_becomes_the_worker_in_place_keeping_its_pid(): void
    {
        $this->app->dispatch('quick');
        $worker = $this->app->startArtisan(['moonrise:work'], $this->queueWork(), groupLeader: true);

        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('quick', 'finished.1') !== null), $worker->stderr());
        $this->assertSame($worker->pid, $this->app->ledger('quick', 'finished.1')['pid']);

        $worker->signal(SIGTERM);
        $this->assertSame(0, $worker->wait());
    }

    /** @return array<string, string> */
    private function queueWork(): array
    {
        return [
            'MOONRISE_PROCESS_MANAGER' => 'queue-work',
            'MOONRISE_WORKER_QUEUES' => 'database:default',
            'MOONRISE_WORKER_TIMEOUT' => '60',
            'MOONRISE_QUEUE_WORK_OPTIONS' => '{"sleep":1}',
        ];
    }
}
