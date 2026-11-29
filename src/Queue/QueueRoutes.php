<?php

// M5-D2's two queue variables, as the compiler writes them on every workload:
//   - MOONRISE_QUEUE_ROUTES, {"routes": {...}, "fallback": ...} in PlacementMap's config shape with physical queue
//     names: when set it is authoritative, replacing the "moonrise" connection's own routes and fallback; without it
//     an app routes exactly as its config/queue.php says (the M0 probe app does);
//   - MOONRISE_QUEUE_INVENTORY, {"sqs": [...]}: every SQS queue the environment consumes, routed or not (a draining
//     queue, a legacy binding). It never places a job; retries and the dead-letter collector read it.
// A value that cannot be read is refused (UnknownQueueRoutes), so the process stops rather than guess: the JSON is read
// with objects and arrays kept apart, "routes" is required, and nothing malformed falls back to an empty map. Kinds the
// inventory may list later are ignored, so a newer compiler never stops an older runtime.

namespace Moonrise\Runtime\Queue;

use Illuminate\Contracts\Config\Repository as Config;
use JsonException;
use Moonrise\Runtime\Queue\Exceptions\UnknownQueueRoutes;
use stdClass;

final readonly class QueueRoutes
{
    private const string ROUTES = 'MOONRISE_QUEUE_ROUTES';

    private const string INVENTORY = 'MOONRISE_QUEUE_INVENTORY';

    /**
     * @param  array{routes: array<string, string|array{connection: string, queue?: string}>, fallback: ?string}|null  $routes
     * @param  list<string>  $consumedSqsQueues
     */
    private function __construct(
        private ?array $routes,
        private array $consumedSqsQueues,
    ) {}

    /** @throws UnknownQueueRoutes */
    public static function fromConfig(Config $config): self
    {
        $routes = self::object($config->get('moonrise.queues.routes'), self::ROUTES);
        $inventory = self::object($config->get('moonrise.queues.inventory'), self::INVENTORY);

        return new self(
            $routes === null ? null : self::routesFrom($routes),
            $inventory === null ? [] : self::sqsQueuesFrom($inventory),
        );
    }

    /**
     * The routes and fallback the router places by.
     *
     * @param  array<string, mixed>  $connection  the "moonrise" connection's own config
     * @return array{routes: array<string, mixed>, fallback: ?string}
     */
    public function routeConfig(array $connection): array
    {
        return $this->routes ?? ['routes' => $connection['routes'] ?? [], 'fallback' => $connection['fallback'] ?? null];
    }

    /** Whether the compiler wrote the routes (so they, not config/queue.php, place every job). */
    public function areFromTheEnvironment(): bool
    {
        return $this->routes !== null;
    }

    /** @return list<string> */
    public function consumedSqsQueues(): array
    {
        return $this->consumedSqsQueues;
    }

    /**
     * The value as a JSON object (arrays and objects kept apart), or null when unset or empty. A config value that
     * is already an array (set by code, not by the environment) is read as the JSON it stands for (fromArray).
     *
     * @throws UnknownQueueRoutes
     */
    private static function object(mixed $value, string $variable): ?stdClass
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return self::fromArray($value);
        }

        if (! is_string($value)) {
            throw UnknownQueueRoutes::unreadable($variable, 'it is not JSON text');
        }

        try {
            $decoded = json_decode($value, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw UnknownQueueRoutes::unreadable($variable, 'it is not valid JSON');
        }

        return $decoded instanceof stdClass ? $decoded : throw UnknownQueueRoutes::unreadable($variable, 'it is not a JSON object');
    }

    /**
     * A PHP array as the JSON it stands for: the document, its routes and each route object are maps; every other
     * array (the inventory's queue list) stays a list.
     *
     * @param  array<array-key, mixed>  $value
     */
    private static function fromArray(array $value): stdClass
    {
        $document = (object) $value;

        if (is_array($value['routes'] ?? null)) {
            $document->routes = (object) array_map(fn (mixed $route): mixed => is_array($route) ? (object) $route : $route, $value['routes']);
        }

        return $document;
    }

    /** @return array{routes: array<string, string|array{connection: string, queue?: string}>, fallback: ?string} */
    private static function routesFrom(stdClass $document): array
    {
        if (! property_exists($document, 'routes') || ! $document->routes instanceof stdClass) {
            throw UnknownQueueRoutes::unreadable(self::ROUTES, '"routes" is missing or not an object');
        }

        $fallback = $document->fallback ?? null;

        if ($fallback !== null && ! is_string($fallback)) {
            throw UnknownQueueRoutes::unreadable(self::ROUTES, '"fallback" is not a connection name');
        }

        $routes = [];

        foreach (get_object_vars($document->routes) as $queue => $route) {
            $routes[(string) $queue] = self::routeFrom((string) $queue, $route);
        }

        return ['routes' => $routes, 'fallback' => $fallback];
    }

    /** @return string|array{connection: string, queue?: string} */
    private static function routeFrom(string $queue, mixed $route): string|array
    {
        if (is_string($route)) {
            return $route;
        }

        $connection = $route instanceof stdClass ? ($route->connection ?? null) : null;
        $physical = $route instanceof stdClass ? (property_exists($route, 'queue') ? $route->queue : $queue) : null;

        if (! is_string($connection) || ! is_string($physical)) {
            throw UnknownQueueRoutes::unreadable(self::ROUTES, "queue \"{$queue}\" has no connection and queue names");
        }

        return ['connection' => $connection, 'queue' => $physical];
    }

    /** @return list<string> */
    private static function sqsQueuesFrom(stdClass $document): array
    {
        if (! property_exists($document, 'sqs')) {
            return [];
        }

        if (! is_array($document->sqs)) {
            throw UnknownQueueRoutes::unreadable(self::INVENTORY, '"sqs" is not a list');
        }

        foreach ($document->sqs as $queue) {
            if (! is_string($queue) || trim($queue) === '') {
                throw UnknownQueueRoutes::unreadable(self::INVENTORY, '"sqs" holds something other than queue names');
            }
        }

        return array_values($document->sqs);
    }
}
