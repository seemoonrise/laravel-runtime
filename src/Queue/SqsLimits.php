<?php

// What an SQS connection can hold, checked before anything is sent: a delay of at most 900 s, and a payload of at most 1 MiB (M5-D16). Moonrise's queue module never sets MaximumMessageSize, so every Moonrise queue keeps SQS's 1 MiB default and no AWS call is needed to learn it. A connection whose Laravel overflow storage (Laravel 13) takes large payloads has no payload limit here. Other transports have neither limit. Also the JobQueueing listener that refuses an oversized payload Laravel is about to send.

namespace Moonrise\Runtime\Queue;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Queue\Events\JobQueueing;
use Moonrise\Runtime\Lambda\Exceptions\DelayTooLongForSqs;
use Moonrise\Runtime\Queue\Exceptions\PayloadTooLargeForSqs;

final readonly class SqsLimits
{
    public const int MAX_PAYLOAD_BYTES = 1_048_576;

    public function __construct(private Config $config) {}

    public function isSqs(string $connection): bool
    {
        return $this->config->get("queue.connections.{$connection}.driver") === 'sqs';
    }

    /** The largest payload the connection takes, or null when it has no such limit. */
    public function payloadLimitFor(string $connection): ?int
    {
        if (! $this->isSqs($connection) || $this->config->get("queue.connections.{$connection}.overflow.enabled") === true) {
            return null;
        }

        return self::MAX_PAYLOAD_BYTES;
    }

    /**
     * @param  string|Closure(): string  $job  the job's name, worked out only when it is refused
     *
     * @throws PayloadTooLargeForSqs
     */
    public function assertPayloadFits(string $connection, int $bytes, string|Closure $job, string $queue): void
    {
        $limit = $this->payloadLimitFor($connection);

        if ($limit !== null && $bytes > $limit) {
            throw PayloadTooLargeForSqs::job(is_string($job) ? $job : $job(), $bytes, $limit, $queue);
        }
    }

    /** @throws DelayTooLongForSqs */
    public function assertDelayFits(string $connection, int $seconds, string $queue): void
    {
        if ($this->isSqs($connection) && $seconds > DelayTooLongForSqs::MAX_SECONDS) {
            throw DelayTooLongForSqs::forDispatch($seconds, $queue);
        }
    }

    /** The JobQueueing listener: Laravel raises the event with the final payload, before it sends anything. */
    public function whenQueueing(JobQueueing $event): void
    {
        $connection = (string) $event->connectionName;

        $this->assertPayloadFits($connection, strlen((string) $event->payload), self::nameOf($event->job), (string) ($event->queue ?? 'default'));
    }

    public static function nameOf(mixed $job): string
    {
        return match (true) {
            $job instanceof Closure => 'Closure',
            is_object($job) && method_exists($job, 'displayName') => (string) $job->displayName(),
            is_object($job) => $job::class,
            default => (string) $job,
        };
    }
}
