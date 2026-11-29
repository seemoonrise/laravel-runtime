<?php

// Decides where each named queue lives, read from the "moonrise" connection's config. A route is either a
// connection name or a connection plus the physical queue name on it:
//   'routes' => ['speed-tests' => 'sqs', 'lambda-jobs' => ['connection' => 'sqs', 'queue' => 'moonrise-m0-lambda-jobs']],
//   'fallback' => 'redis',

namespace Moonrise\Runtime\Queue;

use InvalidArgumentException;
use Moonrise\Runtime\Queue\Exceptions\UnroutableQueue;

final readonly class PlacementMap
{
    /** @param array<string, Placement> $placements */
    private function __construct(
        private array $placements,
        private ?string $fallback,
    ) {}

    /**
     * @param  array{routes?: array<string, string|array{connection?: string, queue?: string}>, fallback?: ?string}  $config
     * @param  string  ...$routerNames  Connections that are themselves routers; routing to one would loop.
     */
    public static function fromConfig(array $config, string ...$routerNames): self
    {
        $placements = [];

        foreach ($config['routes'] ?? [] as $queue => $route) {
            $placements[$queue] = self::placementFromRoute((string) $queue, $route, $routerNames);
        }

        $fallback = $config['fallback'] ?? null;

        if ($fallback !== null) {
            self::assertUsableConnection($fallback, 'the fallback', $routerNames);
        }

        return new self($placements, $fallback);
    }

    public function placementFor(string $queue): Placement
    {
        if (isset($this->placements[$queue])) {
            return $this->placements[$queue];
        }

        if ($this->fallback !== null) {
            return new Placement($this->fallback, $queue);
        }

        throw UnroutableQueue::named($queue);
    }

    /**
     * @param  string|array{connection?: string, queue?: string}  $route
     * @param  list<string>  $routerNames
     */
    private static function placementFromRoute(string $queue, string|array $route, array $routerNames): Placement
    {
        $connection = is_array($route) ? (string) ($route['connection'] ?? '') : $route;
        $physicalQueue = is_array($route) ? ($route['queue'] ?? $queue) : $queue;

        self::assertUsableConnection($connection, "queue [{$queue}]", $routerNames);

        if (trim((string) $physicalQueue) === '') {
            throw new InvalidArgumentException("Moonrise: queue [{$queue}] has a blank physical queue name.");
        }

        return new Placement($connection, (string) $physicalQueue);
    }

    /** @param list<string> $routerNames */
    private static function assertUsableConnection(string $connection, string $subject, array $routerNames): void
    {
        if (trim($connection) === '') {
            throw new InvalidArgumentException("Moonrise: {$subject} has no connection name.");
        }

        if (in_array($connection, $routerNames, true)) {
            throw new InvalidArgumentException("Moonrise: {$subject} points back at the router [{$connection}], which would loop forever.");
        }
    }
}
