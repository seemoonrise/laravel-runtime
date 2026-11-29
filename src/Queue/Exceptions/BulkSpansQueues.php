<?php

// Thrown when the jobs of one bulk push (a batch) with no queue of its own name different logical queues: a bulk goes to one connection and queue under one logical name, so nothing is sent rather than a batch being split, half enqueued, or stamped with a queue some of its jobs never named.

namespace Moonrise\Runtime\Queue\Exceptions;

use RuntimeException;

final class BulkSpansQueues extends RuntimeException
{
    /** @param list<string> $queues each "logical (connection: physical)" */
    public static function between(array $queues): self
    {
        return new self('Moonrise: these jobs name different queues ('.implode(', ', $queues).'); a bulk push goes to one queue, so nothing was sent. Give the batch one queue with onQueue().');
    }
}
