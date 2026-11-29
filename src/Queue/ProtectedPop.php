<?php

// The pop callback that makes ECS task protection activity-based (M3-D15), registered with Worker::popUsing under
// this process's worker name. Laravel calls it as $callback($popJobCallback, $queue) for EVERY pop, empty ones
// included (Laravel 12 Worker.php:380-385, Laravel 13 Worker.php:491-492):
//   0. drop any busy marker this process still holds (a missed JobAttempted: the backstop);
//   1. under the SHARED gate lock, check the coordinator recorded ECS-confirmed protection with the lease margin left;
//      if not, ask for protection when worth it (WorkHint) and pop nothing;
//   2. still under the shared lock, take this process's busy marker; then let the gate lock go;
//   3. pop the queues in order, skipping paused ones (the callback bypasses Laravel's own check);
//   4. nothing popped: let the marker go; a job: return it STILL HOLDING the marker, and remember that job. Only
//      that job's JobAttempted lets the marker go (ActivityListener), after the handler and after the reservation was
//      released or failed. A sync child the handler runs (dispatchSync, a sync chain or batch) fires its own
//      JobAttempted through SyncQueue while the outer job keeps working; it is not the popped job, so it never counts.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;
use Moonrise\Runtime\Drain\ProtectionGate;
use Throwable;

final class ProtectedPop
{
    /** The job the last pop returned, until its JobAttempted (or the next pop). */
    private ?Job $poppedJob = null;

    public function __construct(
        private readonly ProtectionGate $gate,
        private readonly WorkHint $hint,
        private readonly QueueManager $queues,
        private readonly int $leaseMarginMinutes,
        private string $connectionName,
    ) {}

    /** The connection this worker consumes, learnt at WorkerStarting. */
    public function useConnection(string $connectionName): void
    {
        $this->connectionName = $connectionName;
    }

    /** @param callable(string, int): ?Job $popJobCallback */
    public function __invoke(callable $popJobCallback, string $queue): ?Job
    {
        $this->forgetPoppedJob();
        $this->gate->releaseBusyMarker(afterJob: true);
        $queues = $this->unpaused(explode(',', $queue));

        if (! $this->protectedAndMarkedBusy()) {
            $this->askForProtectionIfWorthIt($queues);

            return null;
        }

        return $this->popHoldingTheMarker($popJobCallback, $queues);
    }

    private function protectedAndMarkedBusy(): bool
    {
        return $this->gate->withSharedLock(function (): bool {
            $until = $this->gate->protectedUntil();

            if ($until === null || $until->lessThan(CarbonImmutable::now()->addMinutes($this->leaseMarginMinutes))) {
                return false;
            }

            $this->gate->takeBusyMarker();

            return true;
        });
    }

    /**
     * @param  callable(string, int): ?Job  $popJobCallback
     * @param  array<int, string>  $queues  index => queue, as Laravel numbers them
     */
    private function popHoldingTheMarker(callable $popJobCallback, array $queues): ?Job
    {
        try {
            foreach ($queues as $index => $queue) {
                if (($job = $popJobCallback($queue, $index)) !== null) {
                    return $this->poppedJob = $job;
                }
            }
        } catch (Throwable $exception) {
            $this->gate->releaseBusyMarker(afterJob: false);

            throw $exception;
        }

        $this->gate->releaseBusyMarker(afterJob: false);

        return null;
    }

    /**
     * Is this the job the last pop returned? The same object, or (as a backstop) the same connection and job id, or
     * the same uuid where the driver gives no id. A SyncJob never is: sync children run inside the popped job.
     */
    public function isThePoppedJob(string $connectionName, Job $job): bool
    {
        if ($this->poppedJob === null || $job instanceof SyncJob) {
            return false;
        }

        if ($job === $this->poppedJob) {
            return true;
        }

        return $connectionName === $this->poppedJob->getConnectionName() && self::sameJob($job, $this->poppedJob);
    }

    public function forgetPoppedJob(): void
    {
        $this->poppedJob = null;
    }

    private static function sameJob(Job $job, Job $popped): bool
    {
        $id = (string) $job->getJobId();

        if ($id !== '') {
            return $id === (string) $popped->getJobId();
        }

        return $job->uuid() !== null && $job->uuid() === $popped->uuid();
    }

    /** @param array<int, string> $queues */
    private function askForProtectionIfWorthIt(array $queues): void
    {
        if ($queues !== [] && $this->hint->worthAsking($this->queues->connection($this->connectionName), array_values($queues))) {
            $this->gate->leaveWant();
        }
    }

    /**
     * @param  list<string>  $queues
     * @return array<int, string> the unpaused ones, keeping their index
     */
    private function unpaused(array $queues): array
    {
        if (! Worker::$pausable) {
            return $queues;
        }

        return array_filter($queues, fn (string $queue) => ! $this->queues->isPaused($this->connectionName, $queue));
    }
}
