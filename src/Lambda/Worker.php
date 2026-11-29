<?php

// The queue Lambda's worker (M5-D4): a job may not run past its invocation. Laravel prefers a job's own $timeout to the worker's, so a job declaring 3,600 s on a 900 s function would be killed by Lambda with no failure handling; here the alarm fires at the smaller of the job's timeout and the time the handler gives it (the invocation's remaining time minus a margin). When it fires, Laravel's own timeout path runs (fail the job if this was its last try or it fails on timeout, then JobTimedOut), the record is settled (a recorded failure deleted, anything else left for SQS), JobAttempted is raised for a job Laravel failed (the exit would skip Laravel's, and job lines count failures by it; one with tries left keeps a start line without an end, an attempt cut short, as on containers), and only then does the process stop, so the invocation never ends with the message's fate undecided. Stopping is exit(1) unless a test replaces it (stopUsing).

namespace Moonrise\Runtime\Lambda;

use Bref\LaravelBridge\Queue\Worker as BrefWorker;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\WorkerOptions;

class Worker extends BrefWorker
{
    /** @var (Closure(int): void)|null replaces the process exit after a timed-out job is settled (tests only) */
    public static ?Closure $stopUsing = null;

    /**
     * @param  Closure(bool): void  $settle  settles this job's record (delete, or leave for SQS); true when its time ran out
     */
    public function runCappedSqsJob(Job $job, string $connectionName, WorkerOptions $options, Closure $settle): void
    {
        if (isset($this->resetScope)) {
            ($this->resetScope)();
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn () => $this->whenTimedOut($job, $options, $settle));
        pcntl_alarm(max($this->timeoutForJob($job, $options), 1));

        try {
            $this->runJob($job, $connectionName, $options);
        } finally {
            pcntl_alarm(0);
        }

        $settle(false);
    }

    /** The job's own timeout, but never beyond the time the handler gave it (the worker's timeout). */
    protected function timeoutForJob($job, WorkerOptions $options)
    {
        $jobTimeout = $job ? $job->timeout() : null;

        return $jobTimeout === null || (int) $jobTimeout <= 0 ? (int) $options->timeout : min((int) $jobTimeout, (int) $options->timeout);
    }

    private function whenTimedOut(Job $job, WorkerOptions $options, Closure $settle): void
    {
        $e = $this->timeoutExceededException($job);

        $this->markJobAsFailedIfWillExceedMaxAttempts($job->getConnectionName(), $job, (int) $options->maxTries, $e);
        $this->markJobAsFailedIfWillExceedMaxExceptions($job->getConnectionName(), $job, $e);
        $this->markJobAsFailedIfItShouldFailOnTimeout($job->getConnectionName(), $job, $e);
        $this->events->dispatch(new JobTimedOut($job->getConnectionName(), $job));

        $settle(true);

        if ($job->hasFailed()) {
            $this->events->dispatch(new JobAttempted($job->getConnectionName(), $job, $e));
        }

        (self::$stopUsing ?? fn (int $status) => exit($status))(1);
    }
}
