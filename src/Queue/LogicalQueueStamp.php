<?php

// M5-D3: every payload the router places carries the logical queue the app used ("moonriseQueue"), so job lines and retries can name it whatever physical queue it ran on. While the router hands a push to the concrete connection (during), it notes the logical queue, the placement and the jobs it is placing. Laravel hands payload callbacks the job object itself (data.command, before serializing it, on Laravel 12 and 13), so the createPayloadUsing callback (forPayload) stamps exactly those job objects, each once, and only for that placement; the router wraps closures in their CallQueuedClosure first, so they are objects too. A string job ("Class@method") has no object: it is only ever placed alone (a bulk holding one is pushed job by job), and its one stamp goes to the first payload built for its placement, which Laravel builds before raising any event. So a push that bypasses the router (an explicit onConnection, or one a listener or a sync job makes meanwhile) is never stamped. An existing key is never overwritten.

namespace Moonrise\Runtime\Queue;

use Closure;

final class LogicalQueueStamp
{
    public const string KEY = 'moonriseQueue';

    /** Redis passes its queue's key ("queues:{name}") to payload callbacks, not the name. */
    private const string REDIS_KEY_PREFIX = 'queues:';

    /**
     * Routed pushes in progress, innermost last, with the stamps they still owe: job objects by identity, and at most
     * one string job.
     *
     * @var list<array{logical: string, placement: Placement, objects: list<object>, strings: int}>
     */
    private static array $routing = [];

    /**
     * @template T
     *
     * @param  list<mixed>  $jobs  the jobs this push places: objects (closures already wrapped), or one string job
     * @param  Closure(): T  $push
     * @return T
     */
    public static function during(string $logical, Placement $placement, array $jobs, Closure $push): mixed
    {
        $objects = array_values(array_filter($jobs, is_object(...)));

        self::$routing[] = ['logical' => $logical, 'placement' => $placement, 'objects' => $objects, 'strings' => count($jobs) - count($objects)];

        try {
            return $push();
        } finally {
            array_pop(self::$routing);
        }
    }

    /**
     * The createPayloadUsing callback.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function forPayload(?string $connection, ?string $queue, array $payload): array
    {
        $innermost = array_key_last(self::$routing);

        if ($innermost === null || ! self::isFor(self::$routing[$innermost]['placement'], $connection, $queue) || ! self::claims($innermost, $payload)) {
            return [];
        }

        // The stamp is used up either way, so an already-stamped payload never leaves one for another dispatch.
        return array_key_exists(self::KEY, $payload) ? [] : [self::KEY => self::$routing[$innermost]['logical']];
    }

    /**
     * Whether the payload is for one of the innermost push's jobs still owed a stamp, using it up.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function claims(int $innermost, array $payload): bool
    {
        $command = $payload['data']['command'] ?? null;

        if (is_object($command)) {
            foreach (self::$routing[$innermost]['objects'] as $index => $job) {
                if ($job === $command) {
                    array_splice(self::$routing[$innermost]['objects'], $index, 1);

                    return true;
                }
            }
        }

        if (is_object($command) || self::$routing[$innermost]['strings'] < 1) {
            return false;
        }

        self::$routing[$innermost]['strings']--;

        return true;
    }

    private static function isFor(Placement $placement, ?string $connection, ?string $queue): bool
    {
        return $placement->connection === $connection
            && ($queue === $placement->queue || $queue === self::REDIS_KEY_PREFIX.$placement->queue);
    }
}
