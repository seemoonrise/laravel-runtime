<?php

// Moonrise's JobFailed listener on Lambda (M5-D4), in place of Bref's: it records the failure through the app's failed-job store and tells Moonrise's SqsJob whether the failure is now held durably, so the handler deletes the message only then. Durable means: the generation-aware database-uuids store (shared, idempotent; null keeps nothing, and file writes under Bref's /tmp, which dies with the instance), a job with a uuid to key it by, and a write that commits at once (inside the job's own transaction it could still be rolled back; should it commit, the next delivery finds the row). A store that throws is reported (by the job's uuid and the exception's class only: a store's error holds the payload), never thrown, so the job's own exception is still reported; the message then stays in SQS and comes back.

namespace Moonrise\Runtime\Lambda;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use RuntimeException;
use Throwable;

final readonly class FailureRecorder
{
    public function __construct(
        private FailedJobProviderInterface $failer,
        private ExceptionHandler $exceptions,
    ) {}

    public function handle(JobFailed $event): void
    {
        $recorded = $this->record($event);

        if ($event->job instanceof SqsJob) {
            $event->job->recordFailure($recorded);
        }
    }

    private function record(JobFailed $event): bool
    {
        $body = $event->job->getRawBody();

        if (GenerationAwareFailedJobProvider::uuidOf($body) === null) {
            return false;
        }

        $durable = $this->failer instanceof GenerationAwareFailedJobProvider && $this->failer->commitsAtOnce();

        try {
            $this->failer->log($event->connectionName, $event->job->getQueue(), $body, $event->exception);
        } catch (Throwable $failure) {
            $this->exceptions->report(new RuntimeException('Moonrise: recording the failure of job ['.GenerationAwareFailedJobProvider::uuidOf($body).'] failed with '.$failure::class.'; its message stays in SQS.'));

            return false;
        }

        return $durable;
    }
}
