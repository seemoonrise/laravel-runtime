<?php

// A job read from SQS by a queue Lambda (M5-D4).
//   - Attempts are the payload's count plus SQS's receive count, so a crash or a timeout that never reached a retry
//     still counts; a retry re-sends the message carrying that whole count (its receive count starts again at 1).
//   - Releasing it (a retry) sends first and deletes the original only once the send succeeded (Bref deletes first,
//     so a failed send lost the job). If the send fails, or the delay is longer than SQS can hold, the job remembers
//     it so the handler leaves the original in SQS: the worst case is a later redelivery, never a lost or early job.
//   - Failing it does not delete the message: Laravel's fail() deletes before JobFailed records the failure, so a
//     failure store that is down would lose the job. The delete waits until FailureRecorder says the failure is in a
//     durable store (failureRecorded), and the handler then acknowledges it.

namespace Moonrise\Runtime\Lambda;

use Bref\LaravelBridge\Queue\SqsJob as BrefSqsJob;
use LogicException;
use Moonrise\Runtime\Lambda\Exceptions\DelayTooLongForSqs;
use Throwable;

class SqsJob extends BrefSqsJob
{
    private bool $replacementFailed = false;

    private bool $failing = false;

    private bool $failureRecorded = false;

    public function attempts()
    {
        return (int) ($this->payload()['attempts'] ?? 0) + max(1, (int) ($this->job['Attributes']['ApproximateReceiveCount'] ?? 1));
    }

    public function fail($e = null)
    {
        $this->failing = true;

        try {
            parent::fail($e);
        } finally {
            $this->failing = false;
        }
    }

    /** While failing, the delete fail() asks for is only marked: the message stays until the failure is recorded. */
    public function delete()
    {
        if ($this->failing) {
            $this->deleted = true;

            return;
        }

        parent::delete();
    }

    /** Whether the failure is now in a shared, durable store, so the message may go. */
    public function recordFailure(bool $recorded): void
    {
        $this->failureRecorded = $recorded;
    }

    public function failureRecorded(): bool
    {
        return $this->failureRecorded;
    }

    /** Deletes the message of a failure that is recorded (through Laravel's delete, which also clears an overflow payload). */
    public function acknowledgeFailure(): void
    {
        parent::delete();
    }

    public function release($delay = 0)
    {
        // After a refused retry, Laravel's worker tries again with its default backoff (often 0). That would run the
        // job early and delete the original, so once refused, the original stays in SQS untouched.
        if ($this->replacementFailed) {
            return;
        }

        try {
            $this->sqs->sendMessage($this->replacementMessage($delay));
        } catch (Throwable $exception) {
            $this->replacementFailed = true;

            throw $exception;
        }

        $this->released = true;
        $this->delete();
    }

    /** True when a retry could not be re-sent; the original message must then stay in SQS. */
    public function replacementFailed(): bool
    {
        return $this->replacementFailed;
    }

    /** @return array<string, mixed> */
    private function replacementMessage($delay): array
    {
        $payload = $this->payload();

        if (! is_array($payload)) {
            throw new LogicException('Moonrise: a message that is not a job is never re-sent; it stays in SQS.');
        }

        $payload['attempts'] = $this->attempts();

        return [
            'QueueUrl' => $this->queue,
            'MessageBody' => json_encode($payload),
            'DelaySeconds' => $this->delaySqsCanHold($delay),
        ];
    }

    private function delaySqsCanHold($delay): int
    {
        $seconds = $this->secondsUntil($delay);

        if ($seconds > DelayTooLongForSqs::MAX_SECONDS) {
            throw DelayTooLongForSqs::seconds($seconds, DelayTooLongForSqs::MAX_SECONDS);
        }

        return $seconds;
    }
}
