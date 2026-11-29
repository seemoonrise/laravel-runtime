<?php

// Unit tests for ProtectionGate, the files a worker task's consumers and its drain coordinator share (M3-D15):
// gate.lock (shared for a pop's decision, exclusive for the coordinator's drop), gate.json (only the protection ECS
// confirmed), busy/{pid}.lock (held from just before a pop until JobAttempted), want/{pid} (a consumer asks for
// protection) and last-activity. Locks are checked from other processes, so the flocks are real.

namespace Moonrise\Runtime\Tests\Unit\Drain;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Tests\Support\Gate\GateProbe;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('posix')]
final class ProtectionGateTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-gate-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    #[Test]
    public function a_new_gate_is_unprotected(): void
    {
        $this->assertNull($this->gate()->protectedUntil());
    }

    #[Test]
    public function it_holds_only_the_protection_the_coordinator_recorded(): void
    {
        $until = CarbonImmutable::parse('2026-10-23 07:00:00.250');

        $this->gate()->recordProtectedUntil($until);
        $this->assertTrue($until->equalTo($this->gate()->protectedUntil()));

        $this->gate()->recordProtectedUntil(null);
        $this->assertNull($this->gate()->protectedUntil());
    }

    #[Test]
    public function an_unreadable_state_file_means_unprotected(): void
    {
        file_put_contents($this->directory.'/gate.json', '{"protectedUntil": "soon');

        $this->assertNull($this->gate()->protectedUntil());
    }

    #[Test]
    public function a_busy_marker_is_held_from_take_until_release_as_other_processes_see_it(): void
    {
        $gate = $this->gate();

        $gate->takeBusyMarker();
        $this->assertSame([getmypid().'.lock'], GateProbe::heldBusyMarkers($this->directory));
        $this->assertTrue($gate->holdsBusyMarker());

        $gate->releaseBusyMarker(afterJob: false);
        $this->assertSame([], GateProbe::heldBusyMarkers($this->directory));
        $this->assertFalse($gate->holdsBusyMarker());
    }

    #[Test]
    public function the_coordinator_sees_a_busy_marker_another_process_holds(): void
    {
        $holder = GateProbe::holdLock($this->directory.'/busy/424242.lock', 'exclusive', 30);

        $this->assertTrue($this->gate()->anyBusyMarkerHeld());

        $holder->killGroup();
        $this->assertFalse($this->gate()->anyBusyMarkerHeld());
    }

    #[Test]
    public function releasing_after_a_job_records_activity_but_an_empty_pop_does_not(): void
    {
        CarbonImmutable::setTestNow('2026-10-23 06:00:00');
        $gate = $this->gate();

        $gate->takeBusyMarker();
        $gate->releaseBusyMarker(afterJob: false);
        $this->assertNull($gate->lastActivity());

        $gate->takeBusyMarker();
        $gate->releaseBusyMarker(afterJob: true);
        $this->assertTrue(CarbonImmutable::parse('2026-10-23 06:00:00')->equalTo($gate->lastActivity()));
    }

    #[Test]
    public function releasing_what_is_not_held_does_nothing(): void
    {
        $this->gate()->releaseBusyMarker(afterJob: true);

        $this->assertNull($this->gate()->lastActivity());
    }

    #[Test]
    public function wants_are_left_seen_and_cleared(): void
    {
        $gate = $this->gate();
        $this->assertFalse($gate->hasWants());

        $gate->leaveWant();
        $this->assertTrue($this->gate()->hasWants());

        $this->gate()->clearWants();
        $this->assertFalse($gate->hasWants());
    }

    #[Test]
    public function the_shared_lock_waits_while_the_coordinator_holds_the_exclusive_one(): void
    {
        $holder = GateProbe::holdLock($this->directory.'/gate.lock', 'exclusive', 1.0);
        $started = microtime(true);

        $this->gate()->withSharedLock(fn () => null);

        $this->assertGreaterThan(0.5, microtime(true) - $started);
        $holder->wait();
    }

    #[Test]
    public function the_exclusive_lock_waits_while_a_consumer_holds_the_shared_one(): void
    {
        $holder = GateProbe::holdLock($this->directory.'/gate.lock', 'shared', 1.0);
        $started = microtime(true);

        $this->gate()->withExclusiveLock(fn () => null);

        $this->assertGreaterThan(0.5, microtime(true) - $started);
        $holder->wait();
    }

    #[Test]
    public function the_lock_returns_what_the_callback_returns(): void
    {
        $this->assertSame('decided', $this->gate()->withSharedLock(fn () => 'decided'));
        $this->assertSame(42, $this->gate()->withExclusiveLock(fn () => 42));
    }

    private function gate(): ProtectionGate
    {
        return new ProtectionGate($this->directory);
    }
}
