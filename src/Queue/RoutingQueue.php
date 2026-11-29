<?php

// The "moonrise" queue connection: a thin router that hands every push to the real connection (and physical
// queue) its queue is placed on, so app code keeps calling onQueue('speed-tests') whether that queue runs on Lambda
// or on containers. It only sends; workers always run against the real connections.
//
// Each push is stamped with its logical queue (LogicalQueueStamp, M5-D3). On an SQS placement nothing is sent with a
// delay over 900 s or a payload over 1 MiB (SqsLimits): later() and pushRaw() check before handing over, push() and
// later() through Laravel's JobQueueing event (the exact payload, before sending; the check that always holds), and a
// bulk checks every job first, its payload built as the concrete connection will build it, so a job too large or too
// late on its own stops the batch before anything is sent. (An SQS bulk is never atomic in Laravel: its chunks are
// sent in turn and a failure leaves earlier chunks sent, and a payload callback whose output changes between one
// job's send and the next can still be refused at that job by JobQueueing.) A bulk with no queue
// of its own must have jobs naming one logical queue, read as Laravel reads them (Laravel 13's #[Queue] and #[Delay]
// attributes included), or it is refused outright.
//
// Why not Laravel 13's queue routes (Queue::route / Queue::forward)? The Bus dispatcher, queued mail, queued
// listeners and notifications consult them, but batches (Batch::add bulk-pushes on one connection) and direct
// Queue::push / pushRaw / bulk calls go straight to the DEFAULT connection. Making this router the default
// connection is what catches those too.
//
// Extends Laravel's base Queue like every built-in connection (QueueManager relies on setContainer()).

namespace Moonrise\Runtime\Queue;

use Closure;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Attributes\Delay as DelayAttribute;
use Illuminate\Queue\Attributes\Queue as QueueAttribute;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Queue;
use LogicException;
use Moonrise\Runtime\Queue\Exceptions\BulkSpansQueues;

use function Illuminate\Support\enum_value;

final class RoutingQueue extends Queue implements QueueContract
{
    public function __construct(
        private readonly QueueFactory $queues,
        private readonly PlacementMap $placements,
        private readonly string $defaultQueue,
        private readonly SqsLimits $limits,
    ) {}

    public function push($job, $data = '', $queue = null)
    {
        $job = self::wrapped($job);
        $logical = $this->logicalName($queue);
        $placement = $this->placements->placementFor($logical);

        return LogicalQueueStamp::during($logical, $placement, [$job], fn () => $this->connectionFor($placement)->push($job, $data, $placement->queue));
    }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $logical = $this->logicalName($queue);
        $placement = $this->placements->placementFor($logical);
        $this->limits->assertPayloadFits($placement->connection, strlen((string) $payload), fn (): string => self::rawJobName((string) $payload), $logical);

        return $this->connectionFor($placement)->pushRaw($payload, $placement->queue, $options);
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        $job = self::wrapped($job);
        $logical = $this->logicalName($queue);
        $placement = $this->placements->placementFor($logical);
        $this->limits->assertDelayFits($placement->connection, $this->secondsUntil($delay), $logical);

        return LogicalQueueStamp::during($logical, $placement, [$job], fn () => $this->connectionFor($placement)->later($delay, $job, $data, $placement->queue));
    }

    public function bulk($jobs, $data = '', $queue = null)
    {
        $jobs = array_map(self::wrapped(...), array_values((array) $jobs));
        $logical = $this->bulkLogicalName($jobs, $queue);
        $placement = $this->placements->placementFor($logical);
        $this->assertEveryJobFits($jobs, $data, $logical, $placement);

        if (array_filter($jobs, fn (mixed $job): bool => ! is_object($job)) !== []) {
            $this->pushOneByOne($jobs, $data, $logical, $placement);

            return null;
        }

        return LogicalQueueStamp::during($logical, $placement, $jobs, fn () => $this->connectionFor($placement)->bulk($jobs, $data, $placement->queue));
    }

    public function size($queue = null)
    {
        $placement = $this->placementFor($queue);

        return $this->connectionFor($placement)->size($placement->queue);
    }

    public function pendingSize($queue = null)
    {
        $placement = $this->placementFor($queue);

        return $this->connectionFor($placement)->pendingSize($placement->queue);
    }

    public function delayedSize($queue = null)
    {
        $placement = $this->placementFor($queue);

        return $this->connectionFor($placement)->delayedSize($placement->queue);
    }

    public function reservedSize($queue = null)
    {
        $placement = $this->placementFor($queue);

        return $this->connectionFor($placement)->reservedSize($placement->queue);
    }

    public function creationTimeOfOldestPendingJob($queue = null)
    {
        $placement = $this->placementFor($queue);

        return $this->connectionFor($placement)->creationTimeOfOldestPendingJob($placement->queue);
    }

    public function pop($queue = null)
    {
        throw new LogicException(
            'Moonrise: the routing connection only sends jobs. Run workers on the real connection the queue is placed on.'
        );
    }

    /**
     * A bulk holding a string job ("Class@method", which has no object to stamp by) is pushed one job at a time, each
     * with its own stamp, as Laravel 12's own bulk does (a job's delay through later()).
     *
     * @param  list<mixed>  $jobs
     */
    private function pushOneByOne(array $jobs, $data, string $logical, Placement $placement): void
    {
        $connection = $this->connectionFor($placement);

        foreach ($jobs as $job) {
            $delay = $this->jobSetting($job, DelayAttribute::class, 'delay');

            LogicalQueueStamp::during($logical, $placement, [$job], fn () => $delay === null
                ? $connection->push($job, $data, $placement->queue)
                : $connection->later($delay, $job, $data, $placement->queue));
        }
    }

    /** A closure as the CallQueuedClosure Laravel would queue it as, so its payload has an object to stamp by. */
    private static function wrapped(mixed $job): mixed
    {
        return $job instanceof Closure ? CallQueuedClosure::create($job) : $job;
    }

    private function logicalName($queue): string
    {
        return (string) (enum_value($queue) ?? $this->defaultQueue);
    }

    private function placementFor($queue): Placement
    {
        return $this->placements->placementFor($this->logicalName($queue));
    }

    /**
     * The one logical queue a bulk goes to: the bulk's own (Laravel's rule), else the queue its jobs name. Laravel
     * would ignore those and use the default; through the router that could quietly misplace or mislabel them, so
     * every job must name the same one.
     *
     * @param  list<mixed>  $jobs
     */
    private function bulkLogicalName(array $jobs, $queue): string
    {
        if ($queue !== null || $jobs === []) {
            return $this->logicalName($queue);
        }

        $named = [];

        foreach ($jobs as $job) {
            $named[$this->logicalName($this->jobSetting($job, QueueAttribute::class, 'queue'))] = true;
        }

        if (count($named) > 1) {
            throw BulkSpansQueues::between(array_map($this->described(...), array_keys($named)));
        }

        return (string) array_key_first($named);
    }

    private function described(string $logical): string
    {
        $placement = $this->placements->placementFor($logical);

        return "{$logical} ({$placement->connection}: {$placement->queue})";
    }

    /**
     * A job's queue or delay as Laravel reads it: on Laravel 13 its property or attribute (the base Queue's
     * getAttributeValue), on Laravel 12 its property.
     */
    private function jobSetting(mixed $job, string $attribute, string $property): mixed
    {
        if (! is_object($job)) {
            return null;
        }

        return method_exists($this, 'getAttributeValue') && class_exists($attribute)
            ? $this->getAttributeValue($job, $attribute, $property)
            : ($job->{$property} ?? null);
    }

    /**
     * On an SQS placement, every job's delay and payload are checked before any is sent. The payload is built as the
     * concrete connection will build it, stamp included, so its size is the size SQS would see.
     *
     * @param  list<mixed>  $jobs
     */
    private function assertEveryJobFits(array $jobs, $data, string $logical, Placement $placement): void
    {
        if (! $this->limits->isSqs($placement->connection)) {
            return;
        }

        foreach ($jobs as $job) {
            $delay = $this->jobSetting($job, DelayAttribute::class, 'delay');

            if ($delay !== null) {
                $this->limits->assertDelayFits($placement->connection, $this->secondsUntil($delay), $logical);
            }

            $this->limits->assertPayloadFits($placement->connection, strlen($this->payloadAsSent($job, $data, $delay, $logical, $placement)), SqsLimits::nameOf($job), $logical);
        }
    }

    /**
     * The payload the concrete connection will build: made here under its connection name, so payload callbacks
     * (the stamp, an app's own) add exactly what they will add there.
     */
    private function payloadAsSent(mixed $job, mixed $data, mixed $delay, string $logical, Placement $placement): string
    {
        $routerName = $this->getConnectionName();
        $this->setConnectionName($placement->connection);

        try {
            return LogicalQueueStamp::during($logical, $placement, [$job], fn (): string => $this->createPayload($job, $placement->queue, $data, $delay));
        } finally {
            $this->setConnectionName($routerName);
        }
    }

    private static function rawJobName(string $payload): string
    {
        $name = json_decode($payload, true)['displayName'] ?? null;

        return is_string($name) ? $name : 'A raw payload';
    }

    private function connectionFor(Placement $placement): QueueContract
    {
        return $this->queues->connection($placement->connection);
    }
}
