<?php

// Retries one failed job by uuid (M5-D6). It goes to the connection and queue it recorded, as queue:retry does, while its logical queue is still placed there. Once that queue has moved (its stamp names a queue the router now places elsewhere), the retry is refused naming both placements, unless the person chose --to-current-placement: a retry never reroutes silently. An unstamped job goes to its recorded queue. A quarantined dead letter (unreadable) is never retried. The pushed payload keeps its uuid (batches count by it), starts its attempts again, refreshes its retryUntil as queue:retry does, and gets a newer generation; only after the push succeeded is the failure forgotten, and only while it still holds the generation that was retried.

namespace Moonrise\Runtime\Queue;

use DateTimeInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Moonrise\Runtime\Queue\Exceptions\UnroutableQueue;
use Throwable;

final readonly class FailedJobRetry
{
    public const string QUARANTINE = 'moonriseQuarantine';

    public function __construct(
        private GenerationAwareFailedJobProvider $failer,
        private QueueFactory $queues,
        private Config $config,
        private Container $container,
    ) {}

    public function retry(string $uuid, bool $toCurrentPlacement): FailedJobOutcome
    {
        $failed = $this->failer->find($uuid);

        if ($failed === null) {
            return FailedJobOutcome::notFound($uuid);
        }

        $payload = (string) $failed->payload;

        if ((json_decode($payload, true)[self::QUARANTINE] ?? false) === true) {
            return FailedJobOutcome::refused($uuid, 'An unreadable dead letter can be forgotten, never retried.');
        }

        $destination = $this->destinationOf(new Placement((string) $failed->connection, (string) $failed->queue), $payload, $toCurrentPlacement);

        if (is_string($destination)) {
            return FailedJobOutcome::refused($uuid, $destination);
        }

        $this->queues->connection($destination->connection)->pushRaw($this->retried($payload), $destination->queue);
        $this->failer->forgetIfGeneration($uuid, GenerationAwareFailedJobProvider::generationOf($payload));

        return FailedJobOutcome::retried($uuid, $destination);
    }

    /** "connection: physical queue", a queue URL read as its queue's name. */
    public static function describe(Placement $placement): string
    {
        return "{$placement->connection}: ".self::physicalName($placement->queue);
    }

    /** Where to send it, or why not. */
    private function destinationOf(Placement $recorded, string $payload, bool $toCurrentPlacement): Placement|string
    {
        $logical = json_decode($payload, true)[LogicalQueueStamp::KEY] ?? null;

        if (! is_string($logical)) {
            return $recorded;
        }

        $current = $this->currentPlacementOf($logical);

        return match (true) {
            $current === null => "Its queue [{$logical}] is no longer routed, so it has nowhere to go.",
            self::samePlace($recorded, $current) => $recorded,
            $toCurrentPlacement => $current,
            default => "Its queue [{$logical}] moved from ".self::describe($recorded).' to '.self::describe($current).'; retry with --to-current-placement to send it to '.self::describe($current).'.',
        };
    }

    private function currentPlacementOf(string $logical): ?Placement
    {
        $router = $this->config->get('queue.connections.'.RoutingConnector::DRIVER);

        try {
            return RoutingConnector::placements($this->config, is_array($router) ? $router : [])->placementFor($logical);
        } catch (UnroutableQueue) {
            return null;
        }
    }

    private static function samePlace(Placement $recorded, Placement $current): bool
    {
        return $recorded->connection === $current->connection && self::physicalName($recorded->queue) === $current->queue;
    }

    /** A queue Lambda records its queue's URL; the router names the queue. */
    private static function physicalName(string $queue): string
    {
        return filter_var($queue, FILTER_VALIDATE_URL) === false ? $queue : basename((string) parse_url($queue, PHP_URL_PATH));
    }

    /** The payload to push: attempts from 0, retryUntil refreshed, a newer generation, the same uuid. */
    private function retried(string $payload): string
    {
        $decoded = (array) json_decode($payload, true);
        $decoded['attempts'] = 0;

        if (isset($decoded['retryUntil'])) {
            $decoded['retryUntil'] = $this->refreshedRetryUntil($decoded) ?? $decoded['retryUntil'];
        }

        return GenerationAwareFailedJobProvider::withNewGeneration(json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * As queue:retry does: the job's own retryUntil, worked out again from the job.
     *
     * @param  array<string, mixed>  $payload
     */
    private function refreshedRetryUntil(array $payload): ?int
    {
        $command = $payload['data']['command'] ?? null;

        try {
            $job = match (true) {
                ! is_string($command) => null,
                str_starts_with($command, 'O:') => unserialize($command),
                $this->container->bound(Encrypter::class) => unserialize($this->container->make(Encrypter::class)->decrypt($command)),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        $retryUntil = is_object($job) && method_exists($job, 'retryUntil') ? $job->retryUntil() : null;

        return $retryUntil instanceof DateTimeInterface ? $retryUntil->getTimestamp() : (is_int($retryUntil) ? $retryUntil : null);
    }
}
