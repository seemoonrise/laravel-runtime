<?php

// Feature tests for ProtectedPop, the popUsing callback that makes protection activity-based (M3-D15). It wraps the
// whole pop, empty ones included: under the shared gate lock it checks that ECS-confirmed protection has the lease
// margin left, takes this process's busy marker, then pops the queues in order (skipping paused ones, which the
// callback must do itself). Busy markers are checked from another process, so the flocks are real.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Queue\ProtectedPop;
use Moonrise\Runtime\Queue\WorkHint;
use Moonrise\Runtime\Tests\Support\Gate\GateProbe;
use Moonrise\Runtime\Tests\Support\Processes;
use Moonrise\Runtime\Tests\Support\Queue\PayloadJob;
use Moonrise\Runtime\Tests\Support\RecordingConnector;
use Moonrise\Runtime\Tests\Support\RecordingQueue;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

#[RequiresPhpExtension('posix')]
final class ProtectedPopTest extends TestCase
{
    private string $directory;

    private ProtectionGate $gate;

    /** @var list<string> */
    private array $popped = [];

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-10-23 06:00:00');
        $this->directory = sys_get_temp_dir().'/moonrise-pop-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->gate = new ProtectionGate($this->directory);
        config()->set('cache.default', 'array');
        config()->set('queue.connections.backend', ['driver' => 'recording']);
        $this->app['queue']->addConnector('recording', fn () => new RecordingConnector);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function an_empty_pop_leaves_no_busy_marker_and_no_activity(): void
    {
        $this->protectFor(minutes: 60);

        $job = $this->pop($this->popper(), 'leads,leads-background');

        $this->assertNull($job);
        $this->assertSame(['leads', 'leads-background'], $this->popped);
        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory));
        $this->assertNull($this->gate->lastActivity());
    }

    #[Test]
    public function the_busy_marker_is_held_from_just_before_the_pop_and_stays_held_with_the_job(): void
    {
        $this->protectFor(minutes: 60);
        $heldDuringPop = null;
        $popper = function (string $queue) use (&$heldDuringPop) {
            $heldDuringPop = GateProbe::heldBusyMarkers($this->directory);

            return $this->job();
        };

        $job = $this->pop($popper, 'default');

        $this->assertInstanceOf(Job::class, $job);
        $this->assertSame([getmypid().'.lock'], $heldDuringPop);
        $this->assertSame([getmypid().'.lock'], GateProbe::heldBusyMarkers($this->directory));
    }

    #[Test]
    public function without_confirmed_protection_nothing_is_popped_and_pending_work_leaves_a_want(): void
    {
        $this->backend()->sizes = ['default' => 2];

        $job = $this->pop($this->popper(), 'default');

        $this->assertNull($job);
        $this->assertSame([], $this->popped);
        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory));
        $this->assertTrue($this->gate->hasWants());
    }

    #[Test]
    public function pops_are_refused_once_the_lease_margin_is_gone(): void
    {
        $this->protectFor(minutes: 4);
        $this->backend()->sizes = ['default' => 1];

        $this->assertNull($this->pop($this->popper(), 'default'));
        $this->assertSame([], $this->popped);
        $this->assertTrue($this->gate->hasWants());
    }

    #[Test]
    public function paused_queues_stay_paused_under_the_callback(): void
    {
        $this->protectFor(minutes: 60);
        $this->app['queue']->pause('backend', 'leads');

        $this->pop($this->popper(), 'leads,leads-background');

        $this->assertSame(['leads-background'], $this->popped);
    }

    #[Test]
    public function a_hold_left_by_a_missed_job_attempted_is_released_by_the_next_pop(): void
    {
        $this->gate->takeBusyMarker();

        $this->pop($this->popper(), 'default');

        $this->assertFalse($this->gate->holdsBusyMarker());
        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory));
        $this->assertNotNull($this->gate->lastActivity(), 'The missed attempt still counts as activity.');
    }

    #[Test]
    public function a_failing_pop_lets_go_of_the_marker_and_reports_the_failure(): void
    {
        $this->protectFor(minutes: 60);

        try {
            $this->pop(fn () => throw new RuntimeException('Connection refused'), 'default');
            $this->fail('The pop failure should reach the worker, which reports it.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Connection refused', $exception->getMessage());
        }

        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory));
    }

    #[Test]
    public function a_pop_waits_for_the_coordinators_drop_then_sees_unprotected_and_pops_nothing(): void
    {
        $this->protectFor(minutes: 60);
        $coordinator = Processes::start(
            [PHP_BINARY, dirname(__DIR__, 2).'/Support/Gate/drop-protection.php', $this->directory, '1.0'],
            ['PATH' => (string) getenv('PATH')], $this->directory, $this->directory.'/coordinator',
        );
        $this->assertTrue($this->waitFor(fn () => is_file($this->directory.'.held')), $coordinator->stderr());
        CarbonImmutable::setTestNow();
        $started = microtime(true);

        $job = $this->pop($this->popper(), 'default');

        $this->assertGreaterThan(0.5, microtime(true) - $started, 'The pop did not wait for the exclusive lock.');
        $this->assertNull($job);
        $this->assertSame([], $this->popped);
        $this->assertSame(0, $coordinator->wait());
        @unlink($this->directory.'.held');
    }

    private function pop(callable $popper, string $queues): ?Job
    {
        $protectedPop = new ProtectedPop($this->gate, new WorkHint(idlePopSeconds: 60), $this->app['queue'], leaseMarginMinutes: 5, connectionName: 'backend');

        return $protectedPop($popper, $queues);
    }

    private function popper(): callable
    {
        return function (string $queue, int $index = 0) {
            $this->popped[] = $queue;

            return null;
        };
    }

    private function protectFor(int $minutes): void
    {
        $this->gate->recordProtectedUntil(CarbonImmutable::now()->addMinutes($minutes));
    }

    private function backend(): RecordingQueue
    {
        return $this->app['queue']->connection('backend');
    }

    private function job(): PayloadJob
    {
        return new PayloadJob($this->app, json_encode(['uuid' => 'u-1', 'displayName' => 'X', 'job' => 'X']), 'backend', 'default');
    }

    private function waitFor(callable $condition): bool
    {
        $deadline = microtime(true) + 5;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                return false;
            }

            usleep(10_000);
        }

        return true;
    }
}
