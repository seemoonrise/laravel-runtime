<?php

// Feature tests for M5-D2's routes in the environment: MOONRISE_QUEUE_ROUTES replaces config/queue.php's routes and fallback when the compiler writes it; without it an app routes exactly as it configured (the M0 probe app does); the inventory never places a job; and routes that cannot be read, or that point back at the router, stop the app at boot. The runtime registers the "moonrise" connection when the app has none, and leaves an app's own alone.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Queue\Exceptions\UnknownQueueRoutes;
use Moonrise\Runtime\Queue\Exceptions\UnroutableQueue;
use Moonrise\Runtime\Queue\RoutingQueue;
use Moonrise\Runtime\Tests\Support\ProbeJob;
use Moonrise\Runtime\Tests\Support\RecordingConnector;
use Moonrise\Runtime\Tests\Support\RecordingQueue;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

final class RoutesFromTheEnvironmentTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.default', 'moonrise');
        $app['config']->set('queue.connections.lambda', ['driver' => 'recorder']);
        $app['config']->set('queue.connections.containers', ['driver' => 'recorder']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['queue']->extend('recorder', fn () => new RecordingConnector);
    }

    #[Test]
    #[DefineEnvironment('configuredRoutes')]
    #[DefineEnvironment('environmentRoutes')]
    public function the_environments_routes_replace_the_configured_ones(): void
    {
        ProbeJob::dispatch()->onQueue('speed-tests');
        ProbeJob::dispatch()->onQueue('reports');

        $this->assertSame(['moonrise-a1-speed-tests'], $this->recorder('containers')->pushedQueues());
        $this->assertSame(['moonrise-a1-reports'], $this->recorder('lambda')->pushedQueues());
    }

    #[Test]
    #[DefineEnvironment('configuredRoutes')]
    #[DefineEnvironment('inventoryOnly')]
    public function with_only_the_inventory_an_app_routes_as_it_configured(): void
    {
        ProbeJob::dispatch()->onQueue('speed-tests');
        ProbeJob::dispatch()->onQueue('anything-else');

        $this->assertSame(['speed-tests'], $this->recorder('lambda')->pushedQueues());
        $this->assertSame(['anything-else'], $this->recorder('containers')->pushedQueues());
    }

    #[Test]
    #[DefineEnvironment('environmentRoutes')]
    #[DefineEnvironment('inventoryOnly')]
    public function a_queue_only_the_inventory_names_is_unroutable(): void
    {
        $this->expectException(UnroutableQueue::class);

        ProbeJob::dispatch()->onQueue('moonrise-a1-draining');
    }

    #[Test]
    #[DefineEnvironment('environmentRoutesWithFallback')]
    public function a_job_for_a_queue_the_environment_does_not_list_goes_to_its_fallback_connection_under_its_own_name(): void
    {
        ProbeJob::dispatch()->onQueue('reports');
        ProbeJob::dispatch()->onQueue('never-listed');
        ProbeJob::dispatch();

        $this->assertSame(['moonrise-a1-reports'], $this->recorder('lambda')->pushedQueues());
        $this->assertSame(['never-listed', 'default'], $this->recorder('containers')->pushedQueues());
    }

    #[Test]
    #[DefineEnvironment('environmentRoutes')]
    public function without_a_fallback_a_queue_the_environment_does_not_list_is_unroutable(): void
    {
        $this->expectException(UnroutableQueue::class);

        ProbeJob::dispatch()->onQueue('never-listed');
    }

    #[Test]
    public function unreadable_routes_stop_the_app_at_boot(): void
    {
        config()->set('moonrise.queues.routes', '{"routes":');

        $this->expectException(UnknownQueueRoutes::class);

        $this->app->register(MoonriseServiceProvider::class, force: true);
    }

    #[Test]
    public function an_unreadable_inventory_stops_the_app_at_boot(): void
    {
        config()->set('moonrise.queues.inventory', '{"sqs": "x"}');

        $this->expectException(UnknownQueueRoutes::class);

        $this->app->register(MoonriseServiceProvider::class, force: true);
    }

    #[Test]
    public function a_route_back_to_the_router_stops_the_app_at_boot(): void
    {
        config()->set('moonrise.queues.routes', json_encode(['routes' => ['loop' => 'moonrise']]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('points back at the router');

        $this->app->register(MoonriseServiceProvider::class, force: true);
    }

    #[Test]
    #[DefineEnvironment('environmentRoutes')]
    public function the_router_connection_is_registered_when_the_app_has_none(): void
    {
        $this->assertSame('moonrise', config('queue.connections.moonrise.driver'));
        $this->assertInstanceOf(RoutingQueue::class, Queue::connection('moonrise'));
    }

    #[Test]
    #[DefineEnvironment('configuredRoutes')]
    public function an_apps_own_router_connection_is_left_alone(): void
    {
        $this->assertSame(['speed-tests' => 'lambda'], config('queue.connections.moonrise.routes'));
        $this->assertSame('containers', config('queue.connections.moonrise.fallback'));
    }

    protected function configuredRoutes($app): void
    {
        $app['config']->set('queue.connections.moonrise', [
            'driver' => 'moonrise',
            'queue' => 'default',
            'routes' => ['speed-tests' => 'lambda'],
            'fallback' => 'containers',
        ]);
    }

    protected function environmentRoutes($app): void
    {
        $app['config']->set('moonrise.queues.routes', json_encode([
            'routes' => [
                'speed-tests' => ['connection' => 'containers', 'queue' => 'moonrise-a1-speed-tests'],
                'reports' => ['connection' => 'lambda', 'queue' => 'moonrise-a1-reports'],
            ],
            'fallback' => null,
        ]));
    }

    protected function environmentRoutesWithFallback($app): void
    {
        $app['config']->set('moonrise.queues.routes', json_encode([
            'routes' => ['reports' => ['connection' => 'lambda', 'queue' => 'moonrise-a1-reports']],
            'fallback' => 'containers',
        ]));
    }

    protected function inventoryOnly($app): void
    {
        $app['config']->set('moonrise.queues.inventory', json_encode(['sqs' => ['moonrise-a1-speed-tests', 'moonrise-a1-draining']]));
    }

    private function recorder(string $connection): RecordingQueue
    {
        return Queue::connection($connection);
    }
}
