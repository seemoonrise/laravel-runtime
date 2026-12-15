<?php

// Unit tests for DrainCoordinator with activity-based protection (M3-D15). Serving: protection only while a consumer
// is busy or asks for it, dropped (gate first, then ECS) once idle past the grace. Retiring (a newer release is live):
// SIGTERM the workers once; an idle task retires without any protection call, a busy one keeps protection until its
// process group is empty. The gate is a real directory and busy markers are held by other processes.

namespace Moonrise\Runtime\Tests\Unit\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Moonrise\Runtime\Drain\ConsumerReadiness;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\DrainState;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Drain\ReadinessHeartbeat;
use Moonrise\Runtime\Drain\StopRequest;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\QueueDepthLine;
use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\Drain\FakeReleaseSource;
use Moonrise\Runtime\Tests\Support\Drain\FakeTaskProtection;
use Moonrise\Runtime\Tests\Support\Drain\FakeWorkerControl;
use Moonrise\Runtime\Tests\Support\Drain\FixedTaskIdentity;
use Moonrise\Runtime\Tests\Support\Gate\GateProbe;
use Moonrise\Runtime\Tests\Support\Queue\FixedDepthQueues;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('posix')]
final class DrainCoordinatorTest extends TestCase
{
    private FakeReleaseSource $releases;

    private FakeTaskProtection $protection;

    private FakeWorkerControl $workers;

    private CarbonImmutable $now;

    private string $directory;

    private ProtectionGate $gate;

    /** @var list<BackgroundProcess> */
    private array $holders = [];

    protected function setUp(): void
    {
        $this->releases = new FakeReleaseSource(42);
        $this->protection = new FakeTaskProtection;
        $this->workers = new FakeWorkerControl;
        $this->now = CarbonImmutable::parse('2026-10-22 06:00:00');
        CarbonImmutable::setTestNow($this->now);
        $this->directory = sys_get_temp_dir().'/moonrise-coordinator-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->gate = new ProtectionGate($this->directory);
    }

    protected function tearDown(): void
    {
        foreach ($this->holders as $holder) {
            $holder->killGroup();
        }

        CarbonImmutable::setTestNow();
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    #[Test]
    public function an_idle_serving_task_takes_no_protection(): void
    {
        $state = $this->coordinator(myRelease: 42)->tick($this->now);

        $this->assertSame(DrainState::ServingIdle, $state);
        $this->assertSame([], $this->protection->protectedFor);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_want_makes_it_protect_and_only_then_does_the_gate_say_protected(): void
    {
        $gateDuringTheCall = 'not called';
        $this->protection->before = function () use (&$gateDuringTheCall) {
            $gateDuringTheCall = $this->gate->protectedUntil();
        };
        $this->gate->leaveWant();

        $state = $this->coordinator(myRelease: 42)->tick($this->now);

        $this->assertSame(DrainState::ServingProtected, $state);
        $this->assertNull($gateDuringTheCall, 'The gate must not claim protection before ECS confirmed it.');
        $this->assertTrue($this->now->addMinutes(60)->equalTo($this->gate->protectedUntil()));
        $this->assertFalse($this->gate->hasWants());
    }

    #[Test]
    public function when_ecs_refuses_with_deployment_blocked_the_gate_stays_unprotected_and_the_want_waits_quietly(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->coordinator(myRelease: 42, log: new LogLine($stream));

        $state = $coordinator->tick($this->now);

        $this->assertSame(DrainState::ServingIdle, $state, 'No protection is held, so the task is idle as far as ECS is concerned.');
        $this->assertNull($this->gate->protectedUntil());
        $this->assertTrue($this->gate->hasWants(), 'The want must survive, so protection is asked for again once the refusal clears.');
        $this->assertNull($coordinator->takeUnreleasedProtection(), 'A scale-in refusal is expected, not an error to report.');
        $this->assertSame([['moonrise' => 'protection-refused', 'reason' => 'DEPLOYMENT_BLOCKED', 'release' => 42]], $this->loggedLines($stream, only: ['moonrise', 'reason', 'release']));
    }

    #[Test]
    public function a_refusal_that_keeps_coming_back_is_logged_once_and_never_reported_within_the_threshold(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->coordinator(myRelease: 42, log: new LogLine($stream));

        foreach ([0, 1, 2, 60, 300, 599] as $seconds) {
            $this->assertSame(DrainState::ServingIdle, $this->tickAt($coordinator, $seconds));
            $this->assertNull($coordinator->takeUnreleasedProtection());
        }

        $this->assertCount(1, $this->loggedLines($stream));
        $this->assertSame(6, $this->protection->protectAttempts, 'Every tick still asks, so the task protects the moment ECS stops refusing.');
        $this->assertNull($this->gate->protectedUntil());
        $this->assertTrue($this->gate->hasWants());
    }

    #[Test]
    public function a_refusal_that_lasts_past_the_threshold_is_reported_exactly_once_as_a_stuck_scale_in(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $coordinator = $this->coordinator(myRelease: 42);
        $reports = [];

        foreach ([0, 300, 599, 600, 601, 700, 1200, 3600] as $seconds) {
            $this->tickAt($coordinator, $seconds);

            if (($failure = $coordinator->takeUnreleasedProtection()) !== null) {
                $reports[$seconds] = $failure;
            }
        }

        $this->assertSame([600], array_keys($reports), 'Reported once, at ten minutes, and never again.');
        $this->assertNull($reports[600]->refusal, 'The stuck report is an error, so it must not be quiet itself.');
        $this->assertStringContainsString('DEPLOYMENT_BLOCKED', $reports[600]->getMessage());
        $this->assertStringContainsString('10 minutes', $reports[600]->getMessage());
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function the_threshold_is_configurable(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $coordinator = $this->coordinator(myRelease: 42, scaleInStuckAfterMinutes: 2);

        $this->tickAt($coordinator, 0);
        $this->tickAt($coordinator, 119);
        $this->assertNull($coordinator->takeUnreleasedProtection());

        $this->tickAt($coordinator, 120);
        $failure = $coordinator->takeUnreleasedProtection();
        $this->assertInstanceOf(TaskProtectionFailed::class, $failure);
        $this->assertStringContainsString('2 minutes', $failure->getMessage());
    }

    #[Test]
    public function once_the_refusal_clears_the_want_is_served_and_consumers_may_pop(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $coordinator = $this->coordinator(myRelease: 42);
        $this->assertSame(DrainState::ServingIdle, $this->tickAt($coordinator, 0));
        $this->assertSame(DrainState::ServingIdle, $this->tickAt($coordinator, 1));
        $this->assertNull($this->gate->protectedUntil());

        $this->protection->deploymentBlocked = false;

        $this->assertSame(DrainState::ServingProtected, $this->tickAt($coordinator, 2));
        $this->assertTrue($this->now->addSeconds(2)->addMinutes(60)->equalTo($this->gate->protectedUntil()), 'The gate holds the expiry ECS confirmed, so consumers may pop.');
        $this->assertFalse($this->gate->hasWants());
        $this->assertNull($coordinator->takeUnreleasedProtection());
    }

    #[Test]
    public function a_refusal_that_cleared_starts_the_clock_and_the_log_line_afresh_the_next_time(): void
    {
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->coordinator(myRelease: 42, log: new LogLine($stream));

        $this->tickAt($coordinator, 0);
        $this->protection->deploymentBlocked = false;
        $this->tickAt($coordinator, 1);
        $this->assertNotNull($this->gate->protectedUntil());

        // Idle past the grace, protection is dropped; a new want meets a new refusal 20 minutes after the first.
        $this->tickAt($coordinator, 1000);
        $this->assertNull($this->gate->protectedUntil());
        $this->protection->deploymentBlocked = true;
        $this->gate->leaveWant();
        $this->tickAt($coordinator, 1200);
        $this->tickAt($coordinator, 1300);

        $this->assertNull($coordinator->takeUnreleasedProtection(), 'The first refusal was long ago and cleared; this one is 100 seconds old.');
        $this->assertCount(2, $this->loggedLines($stream), 'One line per refusal episode.');
    }

    #[Test]
    public function any_other_refusal_reason_still_reaches_the_loop_to_be_reported(): void
    {
        $this->protection->refusedWith = 'TASK_NOT_VALID';
        $this->gate->leaveWant();
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->coordinator(myRelease: 42, log: new LogLine($stream));

        try {
            $coordinator->tick($this->now);
            $this->fail('A refusal that is not a scale-in must reach the loop, which reports it.');
        } catch (TaskProtectionFailed $exception) {
            $this->assertNull($exception->refusal);
            $this->assertStringContainsString('TASK_NOT_VALID', $exception->getMessage());
        }

        $this->assertNull($this->gate->protectedUntil());
        $this->assertTrue($this->gate->hasWants());
        $this->assertSame([], $this->loggedLines($stream), 'No quiet line for an error.');
    }

    #[Test]
    public function a_failed_call_that_is_not_a_refusal_still_reaches_the_loop_to_be_reported(): void
    {
        $this->protection->failuresToThrow = 1;
        $this->gate->leaveWant();

        $this->expectException(TaskProtectionFailed::class);

        $this->coordinator(myRelease: 42)->tick($this->now);
    }

    #[Test]
    public function a_renewal_refused_with_deployment_blocked_keeps_the_protection_it_has_and_tries_again_next_tick(): void
    {
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->protectedCoordinator(log: new LogLine($stream));
        $this->holdBusyMarker();
        $expiry = $this->gate->protectedUntil();
        $this->protection->deploymentBlocked = true;
        $attempts = $this->protection->protectAttempts;

        $this->assertSame(DrainState::ServingProtected, $this->tickAt($coordinator, 31 * 60));
        $this->assertSame(DrainState::ServingProtected, $this->tickAt($coordinator, 31 * 60 + 15));

        $this->assertTrue($expiry->equalTo($this->gate->protectedUntil()), 'The protection ECS confirmed stays; nothing was extended.');
        $this->assertSame($attempts + 2, $this->protection->protectAttempts, 'The renewal is retried on every tick while it is overdue.');
        $this->assertNull($coordinator->takeUnreleasedProtection());
        $this->assertCount(1, $this->loggedLines($stream));

        $this->protection->deploymentBlocked = false;
        $this->tickAt($coordinator, 31 * 60 + 30);

        $this->assertTrue($this->now->addSeconds(31 * 60 + 30)->addMinutes(60)->equalTo($this->gate->protectedUntil()));
    }

    #[Test]
    public function a_renewal_refused_past_the_threshold_is_reported_once(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->holdBusyMarker();
        $this->protection->deploymentBlocked = true;
        $reports = 0;

        foreach (range(31, 60) as $minute) {
            $this->tickAt($coordinator, $minute * 60);
            $reports += $coordinator->takeUnreleasedProtection() === null ? 0 : 1;
        }

        $this->assertSame(1, $reports);
    }

    #[Test]
    public function a_renewal_refused_with_deployment_blocked_while_stopping_is_quiet_too(): void
    {
        $stop = $this->stopRequest();
        $stream = fopen('php://memory', 'w+');
        $coordinator = $this->protectedCoordinator(stop: $stop, log: new LogLine($stream));
        $this->holdBusyMarker();
        $stop->request();
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, 1));
        $this->protection->deploymentBlocked = true;

        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, 31 * 60));

        $this->assertNull($coordinator->takeUnreleasedProtection(), 'ECS has already asked this task to stop; the refusal changes nothing.');
        $this->assertCount(1, $this->loggedLines($stream));
    }

    #[Test]
    public function a_release_that_is_refused_is_still_an_error(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->protection->releaseRefusedWith = 'DEPLOYMENT_BLOCKED';

        try {
            $this->tickAt($coordinator, 31);
            $this->fail('A refused release is not a refusal of new work and must still reach the loop.');
        } catch (TaskProtectionFailed $exception) {
            $this->assertStringContainsString('DEPLOYMENT_BLOCKED', $exception->getMessage());
        }
    }

    #[Test]
    public function a_busy_consumer_keeps_protection_renewed_through_a_three_hour_job(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->holdBusyMarker();

        foreach (range(1, 180) as $minute) {
            CarbonImmutable::setTestNow($this->now->addMinutes($minute));
            $coordinator->tick($this->now->addMinutes($minute));
        }

        // Taken at 0, renewed at 30, 60, 90, 120, 150 and 180 minutes; never dropped.
        $this->assertCount(7, $this->protection->protectedFor);
        $this->assertSame(0, $this->protection->releases);
        $this->assertNotNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_busy_marker_blocks_the_drop_even_past_the_idle_grace(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->holdBusyMarker();

        $state = $this->tickAt($coordinator, seconds: 120);

        $this->assertSame(DrainState::ServingProtected, $state);
        $this->assertSame(0, $this->protection->releases);
    }

    #[Test]
    public function idle_within_the_grace_it_stays_protected(): void
    {
        $coordinator = $this->protectedCoordinator();

        $state = $this->tickAt($coordinator, seconds: 20);

        $this->assertSame(DrainState::ServingProtected, $state);
        $this->assertSame(0, $this->protection->releases);
    }

    #[Test]
    public function idle_past_the_grace_it_writes_unprotected_first_and_then_calls_ecs(): void
    {
        $coordinator = $this->protectedCoordinator();
        $gateDuringTheCall = 'not called';
        $this->protection->before = function (string $call) use (&$gateDuringTheCall) {
            $gateDuringTheCall = $call === 'release' ? $this->gate->protectedUntil() : $gateDuringTheCall;
        };

        $state = $this->tickAt($coordinator, seconds: 31);

        $this->assertSame(DrainState::ServingIdle, $state);
        $this->assertNull($gateDuringTheCall, 'The gate must say unprotected before ECS is asked to drop it.');
        $this->assertSame(1, $this->protection->releases);
    }

    #[Test]
    public function the_grace_counts_from_the_last_job_not_from_when_protection_was_taken(): void
    {
        $coordinator = $this->protectedCoordinator();
        CarbonImmutable::setTestNow($this->now->addSeconds(25));
        $this->gate->takeBusyMarker();
        $this->gate->releaseBusyMarker(afterJob: true);

        $state = $this->tickAt($coordinator, seconds: 40);

        $this->assertSame(DrainState::ServingProtected, $state);
        $this->assertSame(DrainState::ServingIdle, $this->tickAt($coordinator, seconds: 56));
    }

    #[Test]
    public function a_failed_drop_is_retried_and_the_gate_already_says_unprotected(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->protection->releaseFailuresToThrow = 1;

        try {
            $this->tickAt($coordinator, seconds: 31);
            $this->fail('The failed release should reach the loop.');
        } catch (TaskProtectionFailed) {
        }

        $this->assertNull($this->gate->protectedUntil());
        $this->tickAt($coordinator, seconds: 46);
        $this->assertSame(1, $this->protection->releases);
    }

    #[Test]
    public function a_worker_killed_mid_job_frees_its_marker_and_the_task_counts_as_idle(): void
    {
        $coordinator = $this->protectedCoordinator();
        $holder = $this->holdBusyMarker();
        $this->assertSame(DrainState::ServingProtected, $this->tickAt($coordinator, seconds: 31));

        $holder->killGroup();

        $this->assertSame(DrainState::ServingIdle, $this->tickAt($coordinator, seconds: 46));
        $this->assertSame(1, $this->protection->releases);
    }

    #[Test]
    public function the_drop_waits_for_a_consumer_deciding_under_the_shared_lock(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->holders[] = GateProbe::holdLock($this->directory.'/gate.lock', 'shared', 1.0);
        $started = microtime(true);

        $this->tickAt($coordinator, seconds: 31);

        $this->assertGreaterThan(0.5, microtime(true) - $started);
        $this->assertSame(1, $this->protection->releases);
    }

    #[Test]
    public function an_idle_task_retires_without_any_protection_call(): void
    {
        $coordinator = $this->coordinator(myRelease: 41);

        $this->assertSame(DrainState::Retiring, $coordinator->tick($this->now));
        $this->workers->running = false;
        $this->assertSame(DrainState::Retired, $coordinator->tick($this->now->addSeconds(15)));

        $this->assertSame(1, $this->workers->stopRequests);
        $this->assertSame([], $this->protection->protectedFor);
        $this->assertSame(0, $this->protection->releases);
    }

    #[Test]
    public function a_busy_task_retiring_keeps_protection_until_its_group_is_empty(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->holdBusyMarker();
        $this->releases->live = 43;

        foreach (range(1, 60) as $minute) {
            CarbonImmutable::setTestNow($this->now->addMinutes($minute));
            $this->assertSame(DrainState::Retiring, $coordinator->tick($this->now->addMinutes($minute)));
        }

        $this->assertSame(0, $this->protection->releases);
        $this->assertCount(3, $this->protection->protectedFor, 'Taken, then renewed at 30 and 60 minutes.');

        $this->workers->running = false;
        $this->assertSame(DrainState::Retired, $coordinator->tick($this->now->addMinutes(61)));
        $this->assertSame(1, $this->protection->releases);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_retiring_task_ignores_wants(): void
    {
        $this->gate->leaveWant();

        $this->coordinator(myRelease: 41)->tick($this->now);

        $this->assertSame([], $this->protection->protectedFor);
    }

    #[Test]
    public function a_retiring_task_tells_its_workers_to_stop_exactly_once(): void
    {
        $coordinator = $this->coordinator(myRelease: 41);

        $coordinator->tick($this->now);
        $coordinator->tick($this->now->addMinute());

        $this->assertSame(1, $this->workers->stopRequests);
    }

    #[Test]
    public function overlapping_deploys_retire_n_busy_and_n_plus_1_idle_while_n_plus_2_serves(): void
    {
        $busyN = $this->protectedCoordinator(myRelease: 42);
        $this->holdBusyMarker();
        $this->releases->live = 44;
        $idleNPlus1 = $this->coordinator(myRelease: 43, gate: new ProtectionGate($this->directory.'-n1'));
        $newNPlus2 = $this->coordinator(myRelease: 44, gate: new ProtectionGate($this->directory.'-n2'));

        $this->assertSame(DrainState::Retiring, $busyN->tick($this->now->addSeconds(15)));
        $this->assertSame(DrainState::Retiring, $idleNPlus1->tick($this->now->addSeconds(15)));
        $this->assertSame(DrainState::ServingIdle, $newNPlus2->tick($this->now->addSeconds(15)));
        $this->assertNotNull($this->gate->protectedUntil(), 'N keeps its protection while its job runs.');
        exec('rm -rf '.escapeshellarg($this->directory.'-n1').' '.escapeshellarg($this->directory.'-n2'));
    }

    #[Test]
    public function an_unknown_live_release_is_treated_as_serving(): void
    {
        $this->releases->unavailable = true;

        $state = $this->coordinator(myRelease: 41)->tick($this->now);

        $this->assertSame(DrainState::ServingIdle, $state);
        $this->assertSame(0, $this->workers->stopRequests);
    }

    #[Test]
    public function once_retiring_a_task_does_not_fall_back_to_serving_when_the_live_release_goes_unknown(): void
    {
        $coordinator = $this->coordinator(myRelease: 41);
        $coordinator->tick($this->now);

        $this->releases->unavailable = true;
        $this->workers->running = false;

        $this->assertSame(DrainState::Retired, $coordinator->tick($this->now->addSeconds(15)));
    }

    #[Test]
    public function workers_exiting_on_their_own_while_serving_is_reported_and_protection_dropped(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->workers->running = false;

        $this->assertSame(DrainState::WorkersExited, $this->tickAt($coordinator, seconds: 5));
        $this->assertSame(1, $this->protection->releases);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function a_stop_asked_for_tells_the_workers_to_stop_once_and_says_it_is_stopping(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->coordinator(42, stop: $stop);
        $stop->request();

        $this->assertSame(DrainState::Stopping, $coordinator->tick($this->now));
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $this->assertSame(1, $this->workers->stopRequests, 'once, whoever passed the signal on first');
        $this->assertTrue($coordinator->isStopping());
    }

    #[Test]
    public function a_stop_asked_for_that_ends_with_the_workers_gone_is_a_clean_stop_and_protection_goes(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $stop->request();
        $this->workers->running = false;

        $this->assertSame(DrainState::Stopped, $this->tickAt($coordinator, seconds: 5));
        $this->assertSame(1, $this->protection->releases);
        $this->assertNull($this->gate->protectedUntil());
    }

    #[Test]
    public function the_entrypoints_marker_is_a_stop_asked_for_too_and_the_workers_are_told_once_in_case_it_could_not(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->coordinator(42, stop: $stop);
        touch($this->directory.'/stop-requested');

        $this->assertSame(DrainState::Stopping, $coordinator->tick($this->now));
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $this->assertSame(1, $this->workers->stopRequests, 'a stop that landed as the worker started never reached it from the entrypoint');
        $this->workers->running = false;
        $this->assertSame(DrainState::Stopped, $this->tickAt($coordinator, seconds: 2));
    }

    #[Test]
    public function a_job_in_flight_while_stopping_keeps_its_ecs_protection_renewed_without_reopening_the_gate(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $this->holdBusyMarker();
        $stop->request();
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $protections = count($this->protection->protectedFor);

        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 31 * 60));

        $this->assertSame($protections + 1, count($this->protection->protectedFor), 'renewed at half the lease, as retiring does');
        $this->assertNull($this->gate->protectedUntil(), 'and the gate stays shut to new pops');
    }

    #[Test]
    public function a_release_that_fails_when_the_workers_died_does_not_hold_up_their_replacement(): void
    {
        $coordinator = $this->protectedCoordinator();
        $this->protection->releaseFailuresToThrow = 1;
        $this->workers->running = false;

        $this->assertSame(DrainState::WorkersExited, $this->tickAt($coordinator, seconds: 5));
        $this->assertInstanceOf(TaskProtectionFailed::class, $coordinator->takeUnreleasedProtection());
    }

    #[Test]
    public function a_renewal_refused_while_stopping_is_tried_again_only_at_the_next_renewal(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $this->holdBusyMarker();
        $stop->request();
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $attempts = $this->protection->protectAttempts;
        $this->protection->failuresToThrow = PHP_INT_MAX;

        foreach ([31 * 60, 31 * 60 + 1, 31 * 60 + 2] as $seconds) {
            $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: $seconds));
        }

        $this->assertSame($attempts + 1, $this->protection->protectAttempts, 'one refused attempt, not one a second');
        $this->assertInstanceOf(TaskProtectionFailed::class, $coordinator->takeUnreleasedProtection(), 'kept to report');
    }

    #[Test]
    public function a_stop_with_no_job_in_flight_asks_ecs_for_nothing(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $protections = count($this->protection->protectedFor);
        $stop->request();

        foreach ([1, 31 * 60, 50 * 60] as $seconds) {
            $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: $seconds));
        }

        $this->assertSame($protections, count($this->protection->protectedFor));
    }

    #[Test]
    public function a_release_that_fails_at_a_clean_stop_does_not_hold_the_stop_up(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $stop->request();
        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $this->protection->releaseFailuresToThrow = 1;
        $this->workers->running = false;

        $this->assertSame(DrainState::Stopped, $this->tickAt($coordinator, seconds: 2), 'the task stops once its essential container exits, protected or not');
        $this->assertInstanceOf(TaskProtectionFailed::class, $coordinator->takeUnreleasedProtection());
        $this->assertNull($coordinator->takeUnreleasedProtection(), 'reported once');
    }

    #[Test]
    public function workers_gone_after_the_marker_was_written_mid_tick_are_still_a_clean_stop(): void
    {
        $coordinator = $this->coordinator(42, stop: $this->stopRequest());
        $this->workers->whileLooking = function (): void {
            touch($this->directory.'/stop-requested');
            $this->workers->running = false;
        };

        $this->assertSame(DrainState::Stopped, $coordinator->tick($this->now), 'the trap writes the marker before the worker hears of the stop');
    }

    #[Test]
    public function a_stopping_task_reads_no_release_and_closes_the_gate_but_keeps_ecs_protection_until_its_workers_are_gone(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->protectedCoordinator(stop: $stop);
        $reads = $this->releases->reads;
        $stop->request();

        $this->assertSame(DrainState::Stopping, $this->tickAt($coordinator, seconds: 1));
        $this->assertSame($reads, $this->releases->reads, 'no SSM read once stopping');
        $this->assertNull($this->gate->protectedUntil(), 'no consumer pops a job the task cannot finish');
        $this->assertSame(0, $this->protection->releases, 'ECS protection stays while a job may be in flight');

        $this->workers->running = false;
        $this->assertSame(DrainState::Stopped, $this->tickAt($coordinator, seconds: 2));
        $this->assertSame(1, $this->protection->releases);
    }

    #[Test]
    public function workers_gone_with_no_stop_asked_for_are_still_workers_that_exited(): void
    {
        $coordinator = $this->coordinator(42, stop: $this->stopRequest());
        $this->workers->running = false;

        $this->assertSame(DrainState::WorkersExited, $coordinator->tick($this->now));
        $this->assertFalse($coordinator->isStopping());
    }

    #[Test]
    public function a_task_already_retiring_when_asked_to_stop_still_retires(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->coordinator(41, stop: $stop);

        $this->assertSame(DrainState::Retiring, $coordinator->tick($this->now));
        $stop->request();
        $this->assertSame(DrainState::Retiring, $this->tickAt($coordinator, seconds: 1));
        $this->workers->running = false;
        $this->assertSame(DrainState::Retired, $this->tickAt($coordinator, seconds: 2));
        $this->assertSame(1, $this->workers->stopRequests);
    }

    #[Test]
    public function a_task_asked_to_stop_before_it_retires_stops_without_reading_the_release(): void
    {
        $stop = $this->stopRequest();
        $coordinator = $this->coordinator(41, stop: $stop);
        $stop->request();

        $this->assertSame(DrainState::Stopping, $coordinator->tick($this->now));
        $this->assertSame(0, $this->releases->reads);
        $this->workers->running = false;
        $this->assertSame(DrainState::Stopped, $this->tickAt($coordinator, seconds: 1));
    }

    #[Test]
    public function the_preflight_only_checks_retirement(): void
    {
        $this->workers->running = false;
        $this->gate->leaveWant();

        $this->assertSame(DrainState::ServingIdle, $this->coordinator(myRelease: 42)->preflight($this->now));
        $this->assertSame(DrainState::Retired, $this->coordinator(myRelease: 41)->preflight($this->now));
        $this->assertSame([], $this->protection->protectedFor);
        $this->assertSame(0, $this->workers->stopRequests);
    }

    #[Test]
    public function it_says_when_a_consumer_is_waiting_for_protection(): void
    {
        $coordinator = $this->coordinator(myRelease: 42);
        $this->assertFalse($coordinator->isWanted());

        $this->gate->leaveWant();
        $this->assertTrue($coordinator->isWanted());
    }

    #[Test]
    public function a_serving_task_logs_the_worker_ready_heartbeat_once_a_consumer_is_ready(): void
    {
        [$heartbeat, $marker, $stream] = $this->heartbeat();
        $coordinator = $this->coordinator(myRelease: 42, heartbeat: $heartbeat);

        $coordinator->tick($this->now);
        touch($marker);
        $coordinator->tick($this->now->addSeconds(15));
        $coordinator->tick($this->now->addSeconds(30));

        rewind($stream);
        $this->assertSame(1, substr_count((string) stream_get_contents($stream), '"moonrise":"worker-ready"'));
    }

    #[Test]
    public function a_retiring_task_never_logs_the_heartbeat(): void
    {
        [$heartbeat, $marker, $stream] = $this->heartbeat();
        touch($marker);

        $this->coordinator(myRelease: 41, heartbeat: $heartbeat)->tick($this->now);

        rewind($stream);
        $this->assertSame('', stream_get_contents($stream));
    }

    /** A coordinator that already holds protection, taken at $this->now because a consumer wanted it. */
    private function protectedCoordinator(int $myRelease = 42, ?StopRequest $stop = null, ?LogLine $log = null): DrainCoordinator
    {
        $coordinator = $this->coordinator($myRelease, stop: $stop, log: $log);
        $this->gate->leaveWant();
        $this->assertSame(DrainState::ServingProtected, $coordinator->tick($this->now));

        return $coordinator;
    }

    private function tickAt(DrainCoordinator $coordinator, int $seconds): DrainState
    {
        CarbonImmutable::setTestNow($this->now->addSeconds($seconds));

        return $coordinator->tick($this->now->addSeconds($seconds));
    }

    private function holdBusyMarker(): BackgroundProcess
    {
        return $this->holders[] = GateProbe::holdLock($this->directory.'/busy/'.(900000 + count($this->holders)).'.lock', 'exclusive', 600);
    }

    /** @return array{0: ReadinessHeartbeat, 1: string, 2: resource} */
    private function heartbeat(): array
    {
        $marker = $this->directory.'/consumer-ready';
        $stream = fopen('php://memory', 'w+');
        $readiness = new ConsumerReadiness($this->createStub(QueueFactory::class), $marker);

        return [new ReadinessHeartbeat($readiness, new FixedTaskIdentity, new LogLine($stream), release: 42), $marker, $stream];
    }

    #[Test]
    public function a_serving_task_logs_its_queue_depths_once_a_minute(): void
    {
        $stream = fopen('php://memory', 'w+');
        $depth = new QueueDepthLine(new FixedDepthQueues(['redis:default' => 4]), [['connection' => 'redis', 'queue' => 'default']], new LogLine($stream), new FixedTaskIdentity, 42);
        $coordinator = $this->coordinator(myRelease: 42, depth: $depth);
        $this->workers->running = true;

        $coordinator->tick($this->now);
        $coordinator->tick($this->now->addSeconds(15));
        $coordinator->tick($this->now->addSeconds(60));

        rewind($stream);
        $this->assertSame(2, substr_count((string) stream_get_contents($stream), '"moonrise":"queue-depth"'));
    }

    private function stopRequest(): StopRequest
    {
        return new StopRequest($this->directory.'/stop-requested');
    }

    private function coordinator(int $myRelease, ?ReadinessHeartbeat $heartbeat = null, ?ProtectionGate $gate = null, ?QueueDepthLine $depth = null, ?StopRequest $stop = null, ?LogLine $log = null, int $scaleInStuckAfterMinutes = 10): DrainCoordinator
    {
        return new DrainCoordinator(
            myRelease: $myRelease,
            releases: $this->releases,
            protection: $this->protection,
            workers: $this->workers,
            gate: $gate ?? $this->gate,
            leaseMinutes: 60,
            renewEveryMinutes: 30,
            idleGraceSeconds: 30,
            leaseMarginMinutes: 5,
            heartbeat: $heartbeat,
            depth: $depth,
            stop: $stop,
            log: $log,
            scaleInStuckAfterMinutes: $scaleInStuckAfterMinutes,
        );
    }

    /**
     * What was logged, one decoded object per line.
     *
     * @param  resource  $stream
     * @param  list<string>|null  $only  keep only these keys of each line
     * @return list<array<string, mixed>>
     */
    private function loggedLines(mixed $stream, ?array $only = null): array
    {
        rewind($stream);
        $lines = array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($stream))));

        return array_map(fn (string $line): array => $only === null ? json_decode($line, true) : array_intersect_key(json_decode($line, true), array_flip($only)), $lines);
    }
}
