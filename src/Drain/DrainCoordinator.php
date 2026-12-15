<?php

// Runs inside every worker task and decides, once per tick, how that task behaves (M3-D15, activity-based protection):
//   - serving (no newer release is live): ECS task protection only while a consumer is busy or asks for it (a want).
//     A want makes it protect; the gate records only the expiry ECS confirmed. Once no busy marker is held and none
//     was for the idle grace, it drops protection under the EXCLUSIVE gate lock, writing "unprotected" first and only
//     then calling ECS, so the gate never claims more than ECS gives. Consumers cannot pop without protection
//     (ProtectedPop), so an idle task can be scaled in or replaced at once;
//   - retiring (a newer release is live): SIGTERM the workers once; protection, if a job had it, is kept until the
//     process group is empty, then dropped. An idle task retires without any protection call. One-way, so a later SSM
//     outage cannot undo it.
//   - stopping (the task was asked to stop, StopRequest: ECS's SIGTERM to the entrypoint, or a signal to this loop):
//     the workers are told once, the gate closes to new pops while ECS protection stays (renewed for a job in flight),
//     and once they are gone protection is released, best effort, and the state is Stopped, a clean stop. Only workers gone
//     with no stop asked for are WorkersExited (the code for a worker that died). Retiring, once begun, still wins.
// ECS may refuse protection with DEPLOYMENT_BLOCKED (the service holds more protected tasks than its desired count,
// so it is scaling in): that is expected, not an error. No protection is recorded, so no consumer pops, and the want
// stays for the next tick; the first refusal is logged once (protection-refused), and only one that lasts
// scale_in_refusal_report_minutes is reported, once, as a stuck scale-in. Every other failure is reported as it comes.
// While serving it also logs the worker-ready heartbeat once a consumer has reached its backend (ReadinessHeartbeat),
// and its queues' depths at most once a minute (QueueDepthLine, M5-D14).
// Fargate kills a container 120 s after asking it to stop, so long jobs (some run for hours) only survive a
// deploy because protection keeps ECS from asking at all.

namespace Moonrise\Runtime\Drain;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Drain\Exceptions\LiveReleaseUnknown;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\QueueDepthLine;

final class DrainCoordinator
{
    /** When this coordinator last had ECS confirm protection (or first saw it), for renewals and the idle grace. */
    private ?CarbonImmutable $protectedAt = null;

    private bool $retiring = false;

    /** The workers were told to stop (once, whether for retiring or for a stop asked for). */
    private bool $workersTold = false;

    /** While stopping, the protection ECS confirmed, kept out of the gate so the gate stays shut to new pops. */
    private ?CarbonImmutable $heldUntil = null;

    private ?TaskProtectionFailed $unreleasedProtection = null;

    /** When ECS first refused protection with DEPLOYMENT_BLOCKED in the current run of refusals, until a call succeeds. */
    private ?CarbonImmutable $refusedSince = null;

    /** The current run of refusals lasted past the threshold and was handed to the loop to report. */
    private bool $refusalReported = false;

    /** A release call failed after the gate already said unprotected: retry it. */
    private bool $ecsMayStillProtect = false;

    public function __construct(
        private readonly int $myRelease,
        private readonly ReleaseSource $releases,
        private readonly TaskProtection $protection,
        private readonly WorkerControl $workers,
        private readonly ProtectionGate $gate,
        private readonly int $leaseMinutes = 60,
        private readonly int $renewEveryMinutes = 30,
        private readonly int $idleGraceSeconds = 30,
        private readonly int $leaseMarginMinutes = 5,
        private readonly ?ReadinessHeartbeat $heartbeat = null,
        private readonly ?QueueDepthLine $depth = null,
        private readonly ?StopRequest $stop = null,
        private readonly ?LogLine $log = null,
        private readonly int $scaleInStuckAfterMinutes = 10,
    ) {}

    /** The entrypoint's check before the workers start: a release already replaced must not start them. */
    public function preflight(CarbonImmutable $now): DrainState
    {
        return $this->newerReleaseIsLive() ? DrainState::Retired : DrainState::ServingIdle;
    }

    /** One tick of the loop that runs beside the workers, from the moment they have been started. */
    public function tick(CarbonImmutable $now): DrainState
    {
        if ($this->shouldRetire()) {
            return $this->retire($now);
        }

        // The workers first, then the stop: the entrypoint writes the marker before the worker hears of the stop, so
        // workers seen gone with the marker read after are a clean stop, never mistaken for workers that died.
        if (! $this->workers->isRunning()) {
            return $this->isStopping() ? $this->stoppedAsAsked() : $this->workersExited();
        }

        if ($this->isStopping()) {
            return $this->stopAsAsked($now);
        }

        $this->heartbeat?->announceOnce();
        $this->depth?->logIfDue($now);

        return $this->serve($now);
    }

    /** The task was asked to stop, so the loop should tick again soon and end once the workers are gone. */
    public function isStopping(): bool
    {
        return $this->stop?->isRequested() ?? false;
    }

    /** Something the next tick should answer within a second: a consumer waiting, a stop asked for, workers gone. */
    public function shouldTickSoon(): bool
    {
        return $this->isWanted() || $this->isStopping() || ! $this->workers->isRunning();
    }

    /** A consumer is waiting for protection, so the loop should tick again soon. */
    public function isWanted(): bool
    {
        return ! $this->retiring && $this->gate->hasWants();
    }

    private function serve(CarbonImmutable $now): DrainState
    {
        if (! $this->isProtected($now)) {
            return $this->serveUnprotected($now);
        }

        $this->protectedAt ??= $now;

        if ($this->gate->anyBusyMarkerHeld() || $this->gate->hasWants()) {
            $this->renewIfDue($now);
            $this->gate->clearWants();

            return DrainState::ServingProtected;
        }

        return $this->idleGracePassed($now) && $this->dropIfStillIdle() ? DrainState::ServingIdle : DrainState::ServingProtected;
    }

    private function serveUnprotected(CarbonImmutable $now): DrainState
    {
        $this->releaseLeftoverProtection();

        if (! $this->gate->hasWants()) {
            return DrainState::ServingIdle;
        }

        return $this->protect($now) ? DrainState::ServingProtected : DrainState::ServingIdle;
    }

    private function retire(CarbonImmutable $now): DrainState
    {
        $this->stopWorkersOnce();
        $this->retiring = true;

        if ($this->workers->isRunning()) {
            if ($this->isProtected($now)) {
                $this->renewIfDue($now);
            }

            return DrainState::Retiring;
        }

        $this->dropProtection();

        return DrainState::Retired;
    }

    /**
     * A stop asked for, the workers still running: tell them once (the entrypoint passes its own signal on, but one that
     * landed as the worker started never reached it; a second SIGTERM is harmless to Horizon and queue:work), shut the
     * gate so no consumer pops a job the task cannot finish, and keep a job in flight protected, renewed as retiring
     * renews it, without reopening the gate.
     */
    private function stopAsAsked(CarbonImmutable $now): DrainState
    {
        $this->stopWorkersOnce();
        $this->closeTheGate();
        $this->renewWhileStopping($now);

        return DrainState::Stopping;
    }

    /** Consumers may no longer pop; ECS's protection, if any, is kept (heldUntil) and released once the workers are gone. */
    private function closeTheGate(): void
    {
        $until = $this->gate->protectedUntil();

        if ($until === null) {
            return;
        }

        $this->gate->withExclusiveLock(fn () => $this->gate->recordProtectedUntil(null));
        $this->heldUntil = $until;
        $this->ecsMayStillProtect = true;
    }

    private function renewWhileStopping(CarbonImmutable $now): void
    {
        if ($this->heldUntil === null || ! $this->gate->anyBusyMarkerHeld()) {
            return;
        }

        $renewalDue = $this->protectedAt === null || $now->greaterThanOrEqualTo($this->protectedAt->addMinutes($this->renewEveryMinutes));

        if (! $renewalDue && ! $this->heldUntil->lessThan($now->addMinutes($this->leaseMarginMinutes))) {
            return;
        }

        // A refused renewal (ECS may refuse a stopping task) waits for the next renewal, and is kept to report once.
        // DEPLOYMENT_BLOCKED is the scale-in that stopped this task: expected, so it is only noted, never kept as a failure.
        $this->protectedAt = $now;

        try {
            $this->heldUntil = $this->protection->protect($this->leaseMinutes);
            $this->refusalCleared();
        } catch (TaskProtectionFailed $failure) {
            if ($failure->isScaleInRefusal()) {
                $this->noteScaleInRefusal($now);

                return;
            }

            $this->unreleasedProtection = $failure;
        }
    }

    /**
     * The workers gone after a stop asked for: a clean stop. Protection is released once, best effort: a task stops once
     * its essential container exits, protected or not, so a release that fails is kept for the loop to report and never
     * holds the stop up.
     */
    private function stoppedAsAsked(): DrainState
    {
        $this->releaseBestEffort();

        return DrainState::Stopped;
    }

    /** The workers died with no stop asked for: released best effort too, so a failing release never holds up their replacement. */
    private function workersExited(): DrainState
    {
        $this->releaseBestEffort();

        return DrainState::WorkersExited;
    }

    /** The task is ending: ECS stops it once its essential container exits, protected or not. */
    private function releaseBestEffort(): void
    {
        try {
            $this->dropProtection();
        } catch (TaskProtectionFailed $failure) {
            $this->unreleasedProtection = $failure;
        }

        $this->heldUntil = null;
    }

    /** A protection call that failed as the task stops or ends (a renewal while stopping, the last release), once, for the loop to report. */
    public function takeUnreleasedProtection(): ?TaskProtectionFailed
    {
        [$failure, $this->unreleasedProtection] = [$this->unreleasedProtection, null];

        return $failure;
    }

    /**
     * ECS first; only what it confirmed goes into the gate, and only then may consumers pop. A DEPLOYMENT_BLOCKED refusal
     * (the service is scaling in) is expected: nothing is recorded, the wants stay, and false says so. Any other failure
     * is thrown.
     */
    private function protect(CarbonImmutable $now): bool
    {
        try {
            $until = $this->protection->protect($this->leaseMinutes);
        } catch (TaskProtectionFailed $failure) {
            if (! $failure->isScaleInRefusal()) {
                throw $failure;
            }

            $this->noteScaleInRefusal($now);

            return false;
        }

        $this->refusalCleared();
        $this->gate->withExclusiveLock(fn () => $this->gate->recordProtectedUntil($until));
        $this->protectedAt = $now;
        $this->gate->clearWants();

        return true;
    }

    /** A refused renewal leaves protectedAt alone, so it is tried again on the next tick while the protection ECS confirmed still holds. */
    private function renewIfDue(CarbonImmutable $now): void
    {
        $renewalDue = $this->protectedAt === null || $now->greaterThanOrEqualTo($this->protectedAt->addMinutes($this->renewEveryMinutes));
        $marginGone = $this->gate->protectedUntil()?->lessThan($now->addMinutes($this->leaseMarginMinutes)) ?? true;

        if ($renewalDue || $marginGone) {
            $this->protect($now);
        }
    }

    /** One log line for the first refusal of a run; once it has lasted the threshold, one failure for the loop to report. */
    private function noteScaleInRefusal(CarbonImmutable $now): void
    {
        if ($this->refusedSince === null) {
            $this->refusedSince = $now;
            $this->log?->write('protection-refused', [
                'reason' => ProtectionRefusal::DeploymentBlocked->value,
                'release' => $this->myRelease,
                'note' => 'ECS is scaling this service in, so this task takes no new work until protection is granted again',
            ]);
        }

        if ($this->refusalReported || $this->unreleasedProtection !== null || $now->lessThan($this->refusedSince->addMinutes($this->scaleInStuckAfterMinutes))) {
            return;
        }

        $this->refusalReported = true;
        $this->unreleasedProtection = TaskProtectionFailed::because(
            ProtectionRefusal::DeploymentBlocked->value." for {$this->scaleInStuckAfterMinutes} minutes: ECS keeps refusing protection because the service is scaling in, so this scale-in looks stuck"
        );
    }

    /** ECS granted protection: the next refusal is a new run, logged and timed afresh. */
    private function refusalCleared(): void
    {
        $this->refusedSince = null;
        $this->refusalReported = false;
    }

    /** Under the exclusive lock, so no consumer is between its decision and its busy marker. */
    private function dropIfStillIdle(): bool
    {
        $dropped = $this->gate->withExclusiveLock(function (): bool {
            if ($this->gate->anyBusyMarkerHeld() || $this->gate->hasWants()) {
                return false;
            }

            $this->gate->recordProtectedUntil(null);

            return true;
        });

        if ($dropped) {
            $this->releaseEcsProtection();
        }

        return $dropped;
    }

    /** Retired or exited: whatever protection there is goes, gate first. */
    private function dropProtection(): void
    {
        if ($this->gate->protectedUntil() === null && ! $this->ecsMayStillProtect) {
            return;
        }

        $this->gate->withExclusiveLock(fn () => $this->gate->recordProtectedUntil(null));
        $this->releaseEcsProtection();
    }

    private function releaseLeftoverProtection(): void
    {
        if ($this->ecsMayStillProtect) {
            $this->releaseEcsProtection();
        }
    }

    private function releaseEcsProtection(): void
    {
        $this->ecsMayStillProtect = true;
        $this->protectedAt = null;
        $this->protection->release();
        $this->ecsMayStillProtect = false;
    }

    private function isProtected(CarbonImmutable $now): bool
    {
        return $this->gate->protectedUntil()?->greaterThan($now) ?? false;
    }

    /** Idle since the last job ended, or since protection was taken, whichever is later. */
    private function idleGracePassed(CarbonImmutable $now): bool
    {
        $since = max(array_filter([$this->gate->lastActivity(), $this->protectedAt]));

        return $now->greaterThanOrEqualTo($since->addSeconds($this->idleGraceSeconds));
    }

    /** Once stopping, the live release is no longer read (both ends exit 0, and a stopping task ticks every second). */
    private function shouldRetire(): bool
    {
        return $this->retiring || (! $this->isStopping() && $this->newerReleaseIsLive());
    }

    private function newerReleaseIsLive(): bool
    {
        try {
            return $this->releases->liveRelease() > $this->myRelease;
        } catch (LiveReleaseUnknown) {
            return false;
        }
    }

    private function stopWorkersOnce(): void
    {
        if ($this->workersTold) {
            return;
        }

        $this->workers->stop();
        $this->workersTold = true;
    }
}
