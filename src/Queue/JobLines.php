<?php

// One log line when a job attempt starts and one when it ends, in a worker task:
//   {"moonrise":"job-attempt-started","uuid":..,"attempt":1,"job":"App\\Jobs\\X","connection":..,"queue":..,"release":42,"task":"<ARN>"}
//   {"moonrise":"job-attempt-finished", ...the same..., "outcome":"done"|"released"|"failed", "exception":false, "durationMs":2500}
// The end line is written at JobAttempted, which fires last (after the handler, and after the reservation was
// released or failed). A start without an end is an attempt still in flight, or one a crash cut short. "durationMs" is
// the time from the start line to the end line, on an end line whose start line this process wrote (the Queues page's
// longest job reads it, so a retry that keeps the uuid and restarts its attempts is never taken for one long run).
// "queue" is the logical queue the router stamped on the payload (M5-D3), else the job's own queue. On Lambda, "task"
// is the function and its version and each line also names the invocation ("request").
// A delivery Laravel fails on receive without running it (its attempts already past its tries, or past its retry
// time; on Lambda the receive after a crash; in Laravel 13 a crash counted as an exception) has no start line, and its
// end line says "ran": false, so it never counts as an attempt. Every other line has no "ran" (it ran). Where
// LinedCallQueuedHandler is installed, a class job's start line waits until Laravel hands it to that handler, which is
// the proof it ran; a job with a handler of its own (or every job, where the app bound its own CallQueuedHandler)
// is judged at JobProcessing by Laravel's tries and retry-time rule instead.
// Only ids and names are logged: never the payload.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\JobName;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Logging\LogLine;

final class JobLines
{
    /** @var array<string, true> the deliveries started without a line, because Laravel fails them before running */
    private array $notRun = [];

    /** @var array<string, string> the class-job deliveries whose start line waits for the handler, by connection */
    private array $waiting = [];

    /** @var array<string, CarbonImmutable> when each delivery's start line was written */
    private array $startedAt = [];

    /**
     * @param  (Closure(): ?string)|null  $request  the invocation being handled, on Lambda
     * @param  int|null  $workerMaxTries  the worker's --tries, for a job with no tries of its own (null when unknown)
     * @param  bool  $handlerMarksRuns  whether LinedCallQueuedHandler runs class jobs here, calling running()
     */
    public function __construct(
        private readonly LogLine $log,
        private readonly TaskIdentity $task,
        private readonly ?int $release,
        private readonly ?Closure $request = null,
        private readonly ?int $workerMaxTries = null,
        private readonly bool $handlerMarksRuns = false,
    ) {}

    public function started(JobProcessing $event): void
    {
        if ($this->handlerMarksRuns && self::isClassJob($event->job)) {
            $this->waiting[self::delivery($event->job)] = $event->connectionName;

            return;
        }

        if ($this->failsBeforeRunning($event->job)) {
            $this->notRun[self::delivery($event->job)] = true;

            return;
        }

        $this->writeStart($event->connectionName, $event->job);
    }

    /** Laravel has handed the delivery to its handler: past every check, so it runs, and its start line is due. */
    public function running(Job $job): void
    {
        $connectionName = $this->waiting[self::delivery($job)] ?? null;

        if ($connectionName === null) {
            return;
        }

        unset($this->waiting[self::delivery($job)]);
        $this->writeStart($connectionName, $job);
    }

    public function finished(JobAttempted $event): void
    {
        $delivery = self::delivery($event->job);
        $ran = ! isset($this->notRun[$delivery]) && ! isset($this->waiting[$delivery]);
        $startedAt = $this->startedAt[$delivery] ?? null;
        unset($this->notRun[$delivery], $this->waiting[$delivery], $this->startedAt[$delivery]);

        $this->log->write('job-attempt-finished', [
            ...$this->describe($event->connectionName, $event->job),
            'outcome' => $this->outcome($event->job),
            'exception' => ! $event->successful(),
            ...($ran ? [] : ['ran' => false]),
            ...($startedAt === null ? [] : ['durationMs' => (int) round($startedAt->diffInMilliseconds(CarbonImmutable::now()))]),
        ]);
    }

    private function writeStart(string $connectionName, Job $job): void
    {
        $this->startedAt[self::delivery($job)] = CarbonImmutable::now();
        $this->log->write('job-attempt-started', $this->describe($connectionName, $job));
    }

    /**
     * Laravel's own check before it runs a job (Worker::markJobAsFailedIfAlreadyExceedsMaxAttempts): past its retry
     * time (an empty or 0 one is none, as there), or with attempts past its tries (the job's own, else the worker's;
     * 0 is unlimited). With no tries known, the delivery counts as run, as before.
     */
    private function failsBeforeRunning(Job $job): bool
    {
        $retryUntil = (int) $job->retryUntil();

        if ($retryUntil !== 0) {
            return CarbonImmutable::now()->getTimestamp() > $retryUntil;
        }

        $maxTries = $job->maxTries() ?? $this->workerMaxTries;

        return $maxTries !== null && $maxTries !== 0 && $job->attempts() > $maxTries;
    }

    private static function isClassJob(Job $job): bool
    {
        $handler = $job->payload()['job'] ?? null;

        return is_string($handler) && JobName::parse($handler) === [CallQueuedHandler::class, 'call'];
    }

    private static function delivery(Job $job): string
    {
        return $job->uuid().'#'.$job->attempts();
    }

    /** @return array<string, scalar|null> */
    private function describe(string $connectionName, Job $job): array
    {
        $line = [
            'uuid' => $job->uuid(),
            'attempt' => $job->attempts(),
            'job' => $job->resolveName(),
            'connection' => $connectionName,
            'queue' => self::logicalQueue($job) ?? $job->getQueue(),
            'release' => $this->release,
            'task' => $this->task->taskArn(),
        ];

        return $this->request === null ? $line : [...$line, 'request' => ($this->request)()];
    }

    private static function logicalQueue(Job $job): ?string
    {
        $logical = $job->payload()[LogicalQueueStamp::KEY] ?? null;

        return is_string($logical) ? $logical : null;
    }

    private function outcome(Job $job): string
    {
        return match (true) {
            $job->hasFailed() => 'failed',
            $job->isReleased() => 'released',
            default => 'done',
        };
    }
}
