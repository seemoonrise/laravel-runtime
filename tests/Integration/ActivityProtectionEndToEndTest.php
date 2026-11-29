<?php

// Task 4's integration test (plan test 15): bin/moonrise-worker with a real queue:work, and with a real Horizon (master,
// supervisor, horizon:work under its own workersName), against the fake ECS agent. Jobs arrive with idle gaps longer
// than the grace, so protection is taken and dropped again and again. The agent checks every busy flock itself each
// time it is asked to drop protection: it must never be asked while one is held. Then a newer release goes live and
// the task drains and exits 0, with exactly one attempt per job.

namespace Moonrise\Runtime\Tests\Integration;

use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\FakeAws\FakeAwsServer;
use Moonrise\Runtime\Tests\Support\RedisServer;
use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class ActivityProtectionEndToEndTest extends TestCase
{
    private const string PARAMETER = '/moonrise/a1b2c3/workloads/workers/live-release';

    private const array JOBS = ['one', 'two', 'three'];

    private WorkerApp $app;

    private FakeAwsServer $aws;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
        $this->app->migrate();
        mkdir($this->app->path('aws'));
        $this->aws = FakeAwsServer::start($this->app->path('aws'));
        $this->aws->putParameters([self::PARAMETER => '7']);
        $this->aws->configureAgent(['mode' => 'ok', 'busy_dir' => $this->app->statePath('busy')]);
    }

    protected function tearDown(): void
    {
        $this->aws->stop();
        $this->app->destroy();
    }

    #[Test]
    public function a_queue_work_task_never_loses_protection_while_a_job_is_in_hand(): void
    {
        $task = $this->startTask(['MOONRISE_PROCESS_MANAGER' => 'queue-work', 'MOONRISE_WORKER_QUEUES' => 'database:default']);

        $this->runJobsWithIdleGaps($task, connection: 'database');

        $this->assertDrainsCleanly($task);
    }

    #[Test]
    public function a_horizon_task_never_loses_protection_while_a_job_is_in_hand(): void
    {
        if (! RedisServer::isAvailable()) {
            $this->markTestSkipped('Needs Redis on 127.0.0.1:6379.');
        }

        $task = $this->startTask(['MOONRISE_PROCESS_MANAGER' => 'horizon']);

        $this->runJobsWithIdleGaps($task, connection: 'redis');

        $this->assertDrainsCleanly($task);
    }

    private function runJobsWithIdleGaps(BackgroundProcess $task, string $connection): void
    {
        foreach (self::JOBS as $id) {
            $this->app->dispatch($id, ['connection' => $connection, 'seconds' => '2']);
            $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger($id, 'finished.1') !== null, 30), "{$id} never ran.\n".$task->stderr());
            $this->assertTrue($this->app->waitFor(fn () => $this->lastProtectionCall() === false, 20), "Protection was not dropped after {$id}.\n".$task->stderr());
        }
    }

    private function assertDrainsCleanly(BackgroundProcess $task): void
    {
        $this->aws->putParameters([self::PARAMETER => '8']);

        $this->assertSame(0, $task->wait(60), $task->stderr());

        $calls = $this->aws->requests('ecs-agent');
        $this->assertSame([], array_merge(...array_column($calls, 'violation')), 'The agent was asked to drop protection while a busy flock was held.');
        $this->assertGreaterThanOrEqual(count(self::JOBS), count(array_filter($calls, fn (array $call) => $call['protection'] === false)));

        foreach (self::JOBS as $id) {
            $this->assertNull($this->app->ledger($id, 'started.2'), "{$id} ran twice.");
        }
    }

    private function lastProtectionCall(): ?bool
    {
        $calls = $this->aws->requests('ecs-agent');

        return $calls === [] ? null : end($calls)['protection'];
    }

    /** @param array<string, string> $kind */
    private function startTask(array $kind): BackgroundProcess
    {
        return $this->app->startCommand(['/bin/bash', dirname(__DIR__, 2).'/bin/moonrise-worker'], $kind + [
            'MOONRISE_RELEASE' => '7',
            'MOONRISE_RELEASE_PARAMETER' => self::PARAMETER,
            'MOONRISE_WORKER_TIMEOUT' => '60',
            'MOONRISE_QUEUE_WORK_OPTIONS' => '{"sleep":1}',
            'MOONRISE_DRAIN_TICK_SECONDS' => '1',
            'MOONRISE_DRAIN_WANT_TICK_SECONDS' => '1',
            'MOONRISE_IDLE_GRACE_SECONDS' => '1',
            'MOONRISE_IDLE_POP_SECONDS' => '2',
            'MOONRISE_PREFLIGHT_RETRY_SECONDS' => '0',
            'ECS_AGENT_URI' => $this->aws->url('/agent'),
            'ECS_CONTAINER_METADATA_URI_V4' => $this->aws->url('/metadata'),
            'AWS_CONTAINER_CREDENTIALS_FULL_URI' => $this->aws->url('/creds'),
            'AWS_ENDPOINT_URL' => $this->aws->url(),
            'AWS_REGION' => 'us-east-2',
        ]);
    }
}
