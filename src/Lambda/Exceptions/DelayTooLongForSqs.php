<?php

// Thrown when a job asks to be retried, or is dispatched through the router, later than SQS can hold a message (15
// minutes). Running it early would be wrong: a retry's message is left in SQS (redelivered after its visibility timeout,
// reaching the DLQ after the queue's receive limit), and a dispatch is refused before anything is sent.

namespace Moonrise\Runtime\Lambda\Exceptions;

use RuntimeException;

final class DelayTooLongForSqs extends RuntimeException
{
    /** The longest SQS holds a message back (its DelaySeconds maximum). */
    public const int MAX_SECONDS = 900;

    public static function seconds(int $seconds, int $maximum): self
    {
        return new self("Moonrise: a retry delay of {$seconds}s is longer than SQS allows ({$maximum}s); the message is left in SQS instead.");
    }

    /** A dispatch through the router, refused before it was sent. */
    public static function forDispatch(int $seconds, string $queue): self
    {
        return new self('Moonrise: a delay of '.$seconds.'s is longer than SQS allows ('.self::MAX_SECONDS."s) on queue [{$queue}], so the job was not sent.");
    }
}
