<?php

// Feature tests for `php artisan moonrise:drain`, the loop that runs beside the queue worker in every worker task.
// It ticks every second while a consumer waits for protection, otherwise every tick_seconds; --once only checks
// whether this release was already replaced.

namespace Moonrise\Runtime\Tests\Feature\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Console\Signals;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Moonrise\Runtime\Console\DrainCommand;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Drain\StopRequest;
use Moonrise\Runtime\Tests\Support\Drain\FakeReleaseSource;
use Moonrise\Runtime\Tests\Support\Drain\FakeTaskProtection;
use Moonrise\Runtime\Tests\Support\Drain\FakeWorkerControl;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class DrainCommandTest extends TestCase
{
    private FakeTaskProtection $protection;

    private FakeWorkerControl $workers;

    private FakeReleaseSource $releases;

    private string $directory;

    private ProtectionGate $gate;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->protection = new FakeTaskProtection;
        $this->workers = new FakeWorkerControl;
        $this->releases = new FakeReleaseSource(42);
        $this->directory = sys_get_temp_dir().'/moonrise-drain-command-'.bin2hex(random_bytes(6));
        $this->gate = new ProtectionGate($this->directory);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function once_reports_a_serving_task_without_protecting_it(): void
    {
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();

        $this->artisan('moonrise:drain', ['--once' => true])
            ->expectsOutputToContain('serving')
            ->assertSuccessful();

        $this->assertSame([], $this->protection->protectedFor);
    }

    #[Test]
    public function once_does_not_need_the_worker_to_be_running_yet(): void
    {
        $this->useCoordinatorOnRelease(42);
        $this->workers->running = false;

        $this->artisan('moonrise:drain', ['--once' => true])->assertSuccessful();
    }

    #[Test]
    public function once_on_an_already_retired_release_says_so(): void
    {
        $this->useCoordinatorOnRelease(41);

        $this->artisan('moonrise:drain', ['--once' => true])->assertExitCode(DrainCommand::EXIT_RELEASE_RETIRED);
    }

    #[Test]
    public function once_fails_when_the_check_itself_fails(): void
    {
        Exceptions::fake();
        $this->useCoordinatorOnRelease(42);
        $this->releases->explodes = new RuntimeException('state directory is read-only');

        $this->artisan('moonrise:drain', ['--once' => true])->assertFailed();

        Exceptions::assertReported(RuntimeException::class);
    }

    #[Test]
    public function an_idle_task_retires_once_its_workers_are_gone_without_touching_protection(): void
    {
        $this->useCoordinatorOnRelease(41);
        Sleep::whenFakingSleep(fn () => $this->workers->running = false);

        $this->artisan('moonrise:drain')
            ->expectsOutputToContain('retiring')
            ->expectsOutputToContain('retired')
            ->assertSuccessful();

        Sleep::assertSequence([Sleep::for(1)->seconds()]);
        $this->assertSame([], $this->protection->protectedFor);
        $this->assertSame(0, $this->protection->releases);
    }

    #[Test]
    public function a_failing_tick_is_reported_and_the_loop_carries_on(): void
    {
        Exceptions::fake();
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();
        $this->protection->failuresToThrow = 1;
        Sleep::whenFakingSleep(function () {
            $this->releases->live = 43;
            $this->workers->running = false;
        });

        $this->artisan('moonrise:drain')->assertSuccessful();

        Exceptions::assertReported(TaskProtectionFailed::class);
    }

    #[Test]
    public function the_workers_exiting_while_serving_fails_the_command_so_the_task_is_replaced(): void
    {
        $this->useCoordinatorOnRelease(42);
        Sleep::whenFakingSleep(fn () => $this->workers->running = false);

        $this->artisan('moonrise:drain')
            ->expectsOutputToContain('exited')
            ->assertFailed();
    }

    #[Test]
    public function a_stop_the_entrypoint_records_ends_cleanly_once_the_workers_finish(): void
    {
        config()->set(['moonrise.drain.tick_seconds' => 15, 'moonrise.drain.want_tick_seconds' => 1]);
        $this->useCoordinatorOnRelease(42);
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            match (++$sleeps) {
                1 => (is_dir($this->directory) || mkdir($this->directory, 0777, true)) && touch($this->directory.'/stop-requested'),
                default => $this->workers->running = false,
            };
        });

        $this->artisan('moonrise:drain')
            ->expectsOutputToContain('stopping')
            ->expectsOutputToContain('stopped')
            ->assertSuccessful();

        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(1)->seconds()]);
        $this->assertSame(1, $this->workers->stopRequests, 'told once more, in case the entrypoint could not');
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_sigterm_to_the_drain_loop_itself_is_a_stop_asked_for(): void
    {
        Signals::resolveAvailabilityUsing(fn (): bool => true);
        pcntl_async_signals(true);
        $before = pcntl_signal_get_handler(SIGTERM);
        $guard = false;
        pcntl_signal(SIGTERM, function () use (&$guard): void {
            $guard = true;
        });
        $this->useCoordinatorOnRelease(42);
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            if (++$sleeps === 1) {
                posix_kill(getmypid(), SIGTERM);

                return;
            }

            $this->workers->running = false;
        });

        try {
            $this->artisan('moonrise:drain')->expectsOutputToContain('stopped')->assertSuccessful();
        } finally {
            pcntl_signal(SIGTERM, $before);
        }

        $this->assertSame(1, $this->workers->stopRequests);
        $this->assertFileExists($this->directory.'/stop-requested', 'the stop is recorded where the entrypoint looks too');
    }

    #[Test]
    public function a_protection_release_failing_at_a_clean_stop_is_reported_once_and_still_exits_0(): void
    {
        Exceptions::fake();
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            match (++$sleeps) {
                1 => (is_dir($this->directory) || mkdir($this->directory, 0777, true)) && touch($this->directory.'/stop-requested'),
                2 => [$this->protection->releaseFailuresToThrow, $this->workers->running] = [PHP_INT_MAX, false],
                10 => throw new RuntimeException('the loop kept retrying the release'),
                default => null,
            };
        });

        $this->artisan('moonrise:drain')->expectsOutputToContain('stopped')->assertSuccessful();

        Exceptions::assertReported(TaskProtectionFailed::class);
    }

    #[Test]
    public function workers_that_died_still_fail_the_command_when_the_release_fails_too(): void
    {
        Exceptions::fake();
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            match (++$sleeps) {
                1 => [$this->protection->releaseFailuresToThrow, $this->workers->running] = [PHP_INT_MAX, false],
                10 => throw new RuntimeException('the loop kept retrying the release'),
                default => null,
            };
        });

        $this->artisan('moonrise:drain')->expectsOutputToContain('exited')->assertFailed();

        Exceptions::assertReported(TaskProtectionFailed::class);
    }

    #[Test]
    public function it_waits_the_configured_time_between_ticks_in_one_second_slices(): void
    {
        config()->set(['moonrise.drain.tick_seconds' => 4, 'moonrise.drain.want_tick_seconds' => 1]);
        $this->useCoordinatorOnRelease(42);
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            if (++$sleeps === 6) {
                $this->releases->live = 43;
            }

            if ($sleeps === 7) {
                $this->workers->running = false;
            }
        });

        $this->artisan('moonrise:drain')->assertSuccessful();

        Sleep::assertSequence(array_fill(0, 7, Sleep::for(1)->seconds()));
    }

    #[Test]
    public function a_stop_recorded_while_it_sleeps_is_seen_within_a_second(): void
    {
        config()->set(['moonrise.drain.tick_seconds' => 15, 'moonrise.drain.want_tick_seconds' => 1]);
        $this->useCoordinatorOnRelease(42);
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            if (++$sleeps === 3) {
                is_dir($this->directory) || mkdir($this->directory, 0777, true);
                touch($this->directory.'/stop-requested');
            }

            if ($sleeps === 4) {
                $this->workers->running = false;
            }
        });

        $this->artisan('moonrise:drain')->expectsOutputToContain('stopped')->assertSuccessful();

        Sleep::assertSequence(array_fill(0, 4, Sleep::for(1)->seconds()));
    }

    #[Test]
    public function while_a_consumer_waits_for_protection_it_ticks_every_second(): void
    {
        config()->set('moonrise.drain.want_tick_seconds', 1);
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();
        $this->protection->deploymentBlocked = true;
        Exceptions::fake();
        Sleep::whenFakingSleep(function () {
            $this->releases->live = 43;
            $this->workers->running = false;
        });

        $this->artisan('moonrise:drain')->assertSuccessful();

        Sleep::assertSequence([Sleep::for(1)->seconds()]);
    }

    #[Test]
    public function a_scale_in_refusal_is_not_reported_while_the_loop_keeps_asking(): void
    {
        Exceptions::fake();
        $this->useCoordinatorOnRelease(42);
        $this->gate->leaveWant();
        $this->protection->deploymentBlocked = true;
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            if (++$sleeps === 20) {
                $this->releases->live = 43;
                $this->workers->running = false;
            }
        });

        $this->artisan('moonrise:drain')->assertSuccessful();

        Exceptions::assertNothingReported();
        $this->assertGreaterThan(5, $this->protection->protectAttempts);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_scale_in_refusal_that_never_clears_is_reported_once_by_the_loop(): void
    {
        Exceptions::fake();
        CarbonImmutable::setTestNow('2026-12-15 21:37:00');
        $this->useCoordinatorOnRelease(42, scaleInStuckAfterMinutes: 1);
        $this->gate->leaveWant();
        $this->protection->deploymentBlocked = true;
        $sleeps = 0;
        Sleep::whenFakingSleep(function () use (&$sleeps): void {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(30));

            if (++$sleeps === 10) {
                $this->releases->live = 43;
                $this->workers->running = false;
            }
        });

        $this->artisan('moonrise:drain')->assertSuccessful();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TaskProtectionFailed $failure) => str_contains($failure->getMessage(), 'DEPLOYMENT_BLOCKED'));
    }

    private function useCoordinatorOnRelease(int $myRelease, int $scaleInStuckAfterMinutes = 10): void
    {
        $stop = new StopRequest($this->directory.'/stop-requested');
        $this->app->instance(StopRequest::class, $stop);
        $this->app->instance(DrainCoordinator::class, new DrainCoordinator(
            myRelease: $myRelease,
            releases: $this->releases,
            protection: $this->protection,
            workers: $this->workers,
            gate: $this->gate,
            stop: $stop,
            scaleInStuckAfterMinutes: $scaleInStuckAfterMinutes,
        ));
    }
}
