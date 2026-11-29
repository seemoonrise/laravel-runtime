<?php

// Unit tests for QueueRoutes (M5-D2): MOONRISE_QUEUE_ROUTES, when set, replaces the router connection's own routes and fallback; MOONRISE_QUEUE_INVENTORY lists every SQS queue consumed and never places a job; a value that cannot be read is refused, so the process stops instead of guessing.

namespace Moonrise\Runtime\Tests\Unit\Queue;

use Illuminate\Config\Repository;
use Moonrise\Runtime\Queue\Exceptions\UnknownQueueRoutes;
use Moonrise\Runtime\Queue\QueueRoutes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QueueRoutesTest extends TestCase
{
    private const array CONNECTION = ['driver' => 'moonrise', 'routes' => ['speed-tests' => 'lambda'], 'fallback' => 'containers'];

    #[Test]
    public function the_environments_routes_replace_the_connections_routes_and_fallback(): void
    {
        $routes = QueueRoutes::fromConfig($this->config(['routes' => ['openai-chat' => ['connection' => 'sqs', 'queue' => 'moonrise-a1-openai-chat']], 'fallback' => null]));

        $this->assertSame(
            ['routes' => ['openai-chat' => ['connection' => 'sqs', 'queue' => 'moonrise-a1-openai-chat']], 'fallback' => null],
            $routes->routeConfig(self::CONNECTION),
        );
    }

    #[Test]
    public function without_them_the_connections_own_routes_and_fallback_stay(): void
    {
        $routes = QueueRoutes::fromConfig($this->config(null, ['sqs' => ['moonrise-a1-lambda-jobs']]));

        $this->assertSame(['routes' => ['speed-tests' => 'lambda'], 'fallback' => 'containers'], $routes->routeConfig(self::CONNECTION));
    }

    #[Test]
    public function an_empty_value_counts_as_unset(): void
    {
        $routes = QueueRoutes::fromConfig(new Repository(['moonrise' => ['queues' => ['routes' => '', 'inventory' => '']]]));

        $this->assertSame(['routes' => ['speed-tests' => 'lambda'], 'fallback' => 'containers'], $routes->routeConfig(self::CONNECTION));
        $this->assertSame([], $routes->consumedSqsQueues());
    }

    #[Test]
    public function the_inventory_lists_the_consumed_sqs_queues_and_unknown_kinds_are_ignored(): void
    {
        $routes = QueueRoutes::fromConfig($this->config(null, ['sqs' => ['moonrise-a1-openai-chat', 'moonrise-a1-default-sqs'], 'later-kind' => ['x']]));

        $this->assertSame(['moonrise-a1-openai-chat', 'moonrise-a1-default-sqs'], $routes->consumedSqsQueues());
    }

    #[Test]
    public function routes_and_an_inventory_set_as_php_arrays_are_read_like_their_json(): void
    {
        $routes = QueueRoutes::fromConfig(new Repository(['moonrise' => ['queues' => [
            'routes' => ['routes' => ['reports' => ['connection' => 'sqs', 'queue' => 'moonrise-a1-reports']], 'fallback' => null],
            'inventory' => ['sqs' => ['moonrise-a1-reports']],
        ]]]));

        $this->assertSame(['routes' => ['reports' => ['connection' => 'sqs', 'queue' => 'moonrise-a1-reports']], 'fallback' => null], $routes->routeConfig(self::CONNECTION));
        $this->assertSame(['moonrise-a1-reports'], $routes->consumedSqsQueues());
        $this->assertSame(['routes' => [], 'fallback' => null], QueueRoutes::fromConfig(new Repository(['moonrise' => ['queues' => ['routes' => ['routes' => []]]]]))->routeConfig(self::CONNECTION));
    }

    /** @return array<string, array{string, string}> */
    public static function unreadable(): array
    {
        return [
            'routes that are not JSON' => ['routes', '{"routes":'],
            'routes that are a list' => ['routes', '["openai-chat"]'],
            'routes whose routes are a list' => ['routes', '{"routes": ["sqs"]}'],
            'a route that is a number' => ['routes', '{"routes": {"openai-chat": 5}}'],
            'a route without a connection' => ['routes', '{"routes": {"openai-chat": {"queue": "x"}}}'],
            'a fallback that is not a name' => ['routes', '{"routes": {}, "fallback": 5}'],
            'routes set to null' => ['routes', '{"routes": null, "fallback": "sqs"}'],
            'routes missing' => ['routes', '{"fallback": "sqs"}'],
            'routes that are an empty JSON array' => ['routes', '{"routes": [], "fallback": "sqs"}'],
            'a route that is an empty JSON array' => ['routes', '{"routes": {"openai-chat": []}}'],
            'a route whose physical queue is null' => ['routes', '{"routes": {"reports": {"connection": "sqs", "queue": null}}}'],
            'an inventory that is not JSON' => ['inventory', '{'],
            'an inventory whose sqs is not a list' => ['inventory', '{"sqs": "moonrise-a1-x"}'],
            'an inventory naming a blank queue' => ['inventory', '{"sqs": [""]}'],
            'an inventory whose sqs is an object' => ['inventory', '{"sqs": {}}'],
            'an inventory whose sqs is null' => ['inventory', '{"sqs": null}'],
            'an inventory that is an empty JSON array' => ['inventory', '[]'],
        ];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function a_value_that_cannot_be_read_is_refused(string $setting, string $json): void
    {
        $this->expectException(UnknownQueueRoutes::class);
        $this->expectExceptionMessage($setting === 'routes' ? 'MOONRISE_QUEUE_ROUTES' : 'MOONRISE_QUEUE_INVENTORY');

        QueueRoutes::fromConfig(new Repository(['moonrise' => ['queues' => [$setting => $json]]]));
    }

    /**
     * @param  array<string, mixed>|null  $routes
     * @param  array<string, mixed>|null  $inventory
     */
    private function config(?array $routes, ?array $inventory = null): Repository
    {
        return new Repository(['moonrise' => ['queues' => [
            'routes' => $routes === null ? null : json_encode($routes),
            'inventory' => $inventory === null ? null : json_encode($inventory),
        ]]]);
    }
}
