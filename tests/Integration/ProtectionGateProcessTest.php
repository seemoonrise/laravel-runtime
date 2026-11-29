<?php

// The protection gate with REAL worker processes (WorkerApp): queue:work and horizon:work started as bin/moonrise-worker
// starts them (MOONRISE_WORKER_ENTRYPOINT=1), and this test process playing the drain loop with the real
// DrainCoordinator against a fake ECS (M3-D15, Task 4 tests 3, 6, 7, 10, 11, 12 and the process-exit backstop).

namespace Moonrise\Runtime\Tests\Integration;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\Drain\FakeReleaseSource;
use Moonrise\Runtime\Tests\Support\Drain\FakeTaskProtection;
use Moonrise\Runtime\Tests\Support\Drain\FakeWorkerControl;
use Moonrise\Runtime\Tests\Support\Gate\GateProbe;
use Moonrise\Runtime\Tests\Support\RedisServer;
use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class ProtectionGateProcessTest extends TestCase
{
    private WorkerApp $app;

    private FakeTaskProtection $ecs;

    private ProtectionGate $gate;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
        $this->app->migrate();
        $this->ecs = new FakeTaskProtection;
        $this->gate = new ProtectionGate($this->app->statePath());
    }

    protected function tearDown(): void
    {
        $this->app->destroy();
    }

    #[Test]
    public function an_unprotected_worker_asks_for_protection_and_pops_only_once_ecs_confirmed_it(): void
    {
        $this->app->dispatch('first', ['seconds' => '0.2']);
        $worker = $this->startWorker();

        $this->assertTrue($this->app->waitFor(fn () => $this->gate->hasWants()), $worker->stderr());
        usleep(1_500_000);
        $this->assertNull($this->app->ledger('first', 'started.1'), 'The worker popped without protection.');

        $coordinator = $this->coordinator(idleGraceSeconds: 30);
        $coordinator->tick(CarbonImmutable::now());

        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('first', 'finished.1') !== null), $worker->stderr());
        $this->assertLessThan($this->app->ledger('first', 'started.1')['at'], $this->ecs->protectedAtMicrotime[0]);
    }

    #[Test]
    public function while_ecs_answers_deployment_blocked_the_worker_pops_nothing(): void
    {
        $this->ecs->deploymentBlocked = true;
        $this->app->dispatch('blocked');
        $worker = $this->startWorker();
        $coordinator = $this->coordinator(idleGraceSeconds: 30);

        $deadline = microtime(true) + 4;

        while (microtime(true) < $deadline) {
            try {
                $coordinator->tick(CarbonImmutable::now());
            } catch (TaskProtectionFailed) {
            }

            usleep(250_000);
        }

        $this->assertNull($this->gate->protectedUntil());
        $this->assertNull($this->app->ledger('blocked', 'started.1'), $worker->stderr());
        $this->assertTrue($worker->isRunning());
    }

    #[Test]
    public function a_worker_killed_mid_job_frees_its_marker_and_the_next_tick_drops_protection(): void
    {
        $this->gate->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
        $this->app->dispatch('doomed', ['seconds' => '30']);
        $worker = $this->startWorker();
        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('doomed', 'started.1') !== null), $worker->stderr());
        $this->assertCount(1, GateProbe::heldBusyMarkers($this->app->statePath()));

        $coordinator = $this->coordinator(idleGraceSeconds: 0);
        $coordinator->tick(CarbonImmutable::now());
        $this->assertSame(0, $this->ecs->releases, 'A busy worker kept protection.');

        $worker->killGroup();

        $this->assertSame([], GateProbe::heldBusyMarkers($this->app->statePath()));
        $coordinator->tick(CarbonImmutable::now());
        $this->assertSame(1, $this->ecs->releases);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_worker_that_exits_after_a_missed_job_attempted_leaves_no_hold(): void
    {
        $this->gate->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
        $this->app->dispatch('once', ['seconds' => '1']);

        $worker = $this->startWorker(['--once'], ['MOONRISE_TEST_FORGET_JOB_ATTEMPTED' => '1']);
        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('once', 'started.1') !== null), $worker->stderr());
        $this->assertCount(1, GateProbe::heldBusyMarkers($this->app->statePath()));

        $this->assertSame(0, $worker->wait(), $worker->stderr());
        $this->assertSame([], GateProbe::heldBusyMarkers($this->app->statePath()));
    }

    #[Test]
    public function an_apps_own_pop_callback_for_the_same_name_stops_the_worker_at_start(): void
    {
        $this->gate->recordProtectedUntil(CarbonImmutable::now()->addMinutes(60));
        $this->app->dispatch('never');

        $worker = $this->startWorker([], ['MOONRISE_TEST_FOREIGN_POP' => '1']);

        $this->assertNotSame(0, $worker->wait());
        $this->assertStringContainsString('has no Moonrise pop callback', $worker->stdout().$worker->stderr());
        $this->assertNull($this->app->ledger('never', 'started.1'));
    }

    #[Test]
    public function a_horizon_worker_with_its_own_workers_name_is_gated(): void
    {
        $this->requireRedis();
        $this->app->dispatch('horizon-job', ['connection' => 'redis', 'seconds' => '0.2']);
        $worker = $this->app->startArtisan(
            ['horizon:work', 'redis', '--name=thumbnails-pool', '--supervisor=host:thumbnails', '--queue=default', '--sleep=1', '--tries=1'],
            $this->underTheEntrypoint(),
        );

        $this->assertTrue($this->app->waitFor(fn () => is_file($this->app->statePath('want/'.$worker->pid))), $worker->stderr());
        $this->assertNull($this->app->ledger('horizon-job', 'started.1'), 'horizon:work popped without protection.');

        $this->coordinator(idleGraceSeconds: 30)->tick(CarbonImmutable::now());

        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('horizon-job', 'finished.1') !== null), $worker->stderr());
    }

    #[Test]
    public function a_due_delayed_job_is_popped_within_one_idle_pop_period_with_every_task_idle(): void
    {
        $this->requireRedis();
        $this->app->dispatch('delayed', ['connection' => 'redis', 'delay' => '2']);
        $dueAt = microtime(true) + 2;
        $worker = $this->app->startArtisan(['queue:work', 'redis', '--name=moonrise', '--sleep=1'], $this->underTheEntrypoint(['MOONRISE_IDLE_POP_SECONDS' => '3']));
        $coordinator = $this->coordinator(idleGraceSeconds: 1);

        $ran = $this->app->waitFor(function () use ($coordinator) {
            $coordinator->tick(CarbonImmutable::now());

            return $this->app->ledger('delayed', 'finished.1') !== null;
        }, timeoutSeconds: 15);

        $this->assertTrue($ran, $worker->stderr());
        // Due at $dueAt; idle-pop period 3 s; then a coordinator tick and the worker's next loop (--sleep=1), plus slack.
        $this->assertLessThan($dueAt + 3 + 1 + 3, $this->app->ledger('delayed', 'started.1')['at'], 'It waited much longer than one idle-pop period.');
    }

    /**
     * @param  list<string>  $options
     * @param  array<string, string>  $environment
     */
    private function startWorker(array $options = [], array $environment = []): BackgroundProcess
    {
        return $this->app->startArtisan(['queue:work', 'database', '--name=moonrise', '--sleep=1', ...$options], $this->underTheEntrypoint($environment));
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function underTheEntrypoint(array $extra = []): array
    {
        return $extra + ['MOONRISE_WORKER_ENTRYPOINT' => '1', 'MOONRISE_RELEASE' => '7'];
    }

    private function coordinator(int $idleGraceSeconds): DrainCoordinator
    {
        return new DrainCoordinator(
            myRelease: 7,
            releases: new FakeReleaseSource(7),
            protection: $this->ecs,
            workers: new FakeWorkerControl,
            gate: $this->gate,
            idleGraceSeconds: $idleGraceSeconds,
        );
    }

    private function requireRedis(): void
    {
        if (! RedisServer::isAvailable()) {
            $this->markTestSkipped('Needs Redis on 127.0.0.1:6379.');
        }
    }
}
