<?php

// Feature tests for running queue Lambdas behind the "moonrise" router. Bref's SQS handler reads its connection
// from queue.default and refuses anything that isn't SQS, so with the router as the default every queue Lambda
// would fail on boot. Moonrise points the handler at the concrete SQS connection instead.
// Bref only configures itself on Lambda, which it detects from LAMBDA_TASK_ROOT, so the tests set that.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Bref\LaravelBridge\BrefServiceProvider;
use Bref\LaravelBridge\Queue\QueueHandler;
use Moonrise\Runtime\Lambda\QueueHandler as MoonriseQueueHandler;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

final class BrefQueueConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = '/var/task';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        unset($_SERVER['LAMBDA_TASK_ROOT']);
    }

    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class, BrefServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.connections.moonrise', ['driver' => 'moonrise', 'routes' => ['speed-tests' => 'sqs'], 'fallback' => 'redis']);
        $app['config']->set('queue.connections.sqs', $this->sqsConnection());
        $app['config']->set('queue.connections.lambda-sqs', $this->sqsConnection());
    }

    #[Test]
    #[DefineEnvironment('makeTheRouterTheDefault')]
    public function the_queue_handler_consumes_the_sqs_connection_when_the_router_is_the_default(): void
    {
        $this->assertSame('sqs', $this->handlerConnection());
    }

    #[Test]
    #[DefineEnvironment('makeTheRouterTheDefault')]
    #[DefineEnvironment('useLambdaSqsConnection')]
    public function the_sqs_connection_name_can_be_changed(): void
    {
        $this->assertSame('lambda-sqs', $this->handlerConnection());
    }

    #[Test]
    #[DefineEnvironment('makeSqsTheDefault')]
    public function an_app_whose_default_is_already_sqs_is_left_to_bref(): void
    {
        $this->assertSame('lambda-sqs', $this->handlerConnection());
    }

    #[Test]
    #[DefineEnvironment('makeTheRouterTheDefault')]
    public function moonrises_own_queue_handler_consumes_the_sqs_connection_too(): void
    {
        $this->assertSame('sqs', $this->handlerConnection(MoonriseQueueHandler::class));
    }

    #[Test]
    #[DefineEnvironment('makeSqsTheDefault')]
    public function moonrises_own_queue_handler_follows_an_sqs_default(): void
    {
        $this->assertSame('lambda-sqs', $this->handlerConnection(MoonriseQueueHandler::class));
    }

    protected function makeTheRouterTheDefault($app): void
    {
        $app['config']->set('queue.default', 'moonrise');
    }

    protected function useLambdaSqsConnection($app): void
    {
        $app['config']->set('moonrise.lambda.queue_connection', 'lambda-sqs');
    }

    protected function makeSqsTheDefault($app): void
    {
        $app['config']->set('queue.default', 'lambda-sqs');
    }

    /** @param class-string $handlerClass */
    private function handlerConnection(string $handlerClass = QueueHandler::class): string
    {
        $handler = $this->app->make($handlerClass);

        return (new ReflectionProperty($handler, 'connection'))->getValue($handler);
    }

    /** @return array<string, string> */
    private function sqsConnection(): array
    {
        return [
            'driver' => 'sqs',
            'key' => 'test',
            'secret' => 'test',
            'prefix' => 'https://sqs.us-east-2.amazonaws.com/424242424242',
            'queue' => 'moonrise-m0-default',
            'region' => 'us-east-2',
        ];
    }
}
