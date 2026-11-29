<?php

// Feature tests for building the real DrainCoordinator from a worker task's environment.

namespace Moonrise\Runtime\Tests\Feature\Drain;

use Carbon\CarbonImmutable;
use LogicException;
use Moonrise\Runtime\Aws\Exceptions\RoleCredentialsMissing;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\FakeAws\FakeAwsServer;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class DrainCoordinatorFactoryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnvironment = [];

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.release', '42');
        $app['config']->set('moonrise.drain.release_parameter', '/moonrise/m0/live-release');
        $app['config']->set('moonrise.ecs.agent_uri', 'http://169.254.170.2/api/task-abc');
        $app['config']->set('moonrise.aws.region', 'us-east-2');

        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', '/v2/credentials/task-abc');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnvironment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }

        parent::tearDown();
    }

    #[Test]
    public function a_fully_configured_worker_task_gets_a_coordinator(): void
    {
        $this->assertInstanceOf(DrainCoordinator::class, $this->app->make(DrainCoordinator::class));
    }

    #[Test]
    #[TestWith(['42-hotfix'])]
    #[TestWith(['0'])]
    #[TestWith(['-3'])]
    public function a_release_that_is_not_a_positive_number_is_refused(string $release): void
    {
        config()->set('moonrise.release', $release);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MOONRISE_RELEASE');

        $this->app->make(DrainCoordinator::class);
    }

    #[Test]
    #[TestWith(['moonrise.release', 'MOONRISE_RELEASE'])]
    #[TestWith(['moonrise.drain.release_parameter', 'MOONRISE_RELEASE_PARAMETER'])]
    #[TestWith(['moonrise.ecs.agent_uri', 'ECS_AGENT_URI'])]
    #[TestWith(['moonrise.aws.region', 'AWS_REGION'])]
    public function a_missing_setting_is_named_by_its_environment_variable(string $key, string $variable): void
    {
        config()->set($key, null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($variable);

        $this->app->make(DrainCoordinator::class);
    }

    #[Test]
    public function a_task_without_role_credentials_is_named(): void
    {
        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', false);

        $this->expectException(RoleCredentialsMissing::class);
        $this->expectExceptionMessage('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');

        $this->app->make(DrainCoordinator::class);
    }

    #[Test]
    public function the_live_release_is_read_with_the_task_role_not_with_keys_in_the_environment(): void
    {
        $directory = sys_get_temp_dir().'/moonrise-factory-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $aws = FakeAwsServer::start($directory);

        try {
            $aws->putParameters(['/moonrise/m0/live-release' => '42']);
            config()->set('moonrise.ecs.agent_uri', $aws->url('/agent'));
            $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', false);
            $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_FULL_URI', $aws->url('/creds'));
            $this->setEnvironment('AWS_ENDPOINT_URL', $aws->url());
            $this->setEnvironment('AWS_ACCESS_KEY_ID', 'AKIAAPPOWNKEYS');
            $this->setEnvironment('AWS_SECRET_ACCESS_KEY', 'app-own-secret');

            $this->app->make(DrainCoordinator::class)->preflight(CarbonImmutable::now());

            $this->assertSame('ASIAFAKEROLE', $aws->requests('ssm')[0]['signedWith'] ?? null);
        } finally {
            $aws->stop();
            exec('rm -rf '.escapeshellarg($directory));
        }
    }

    #[Test]
    public function the_coordinator_logs_the_heartbeat_with_this_tasks_arn(): void
    {
        $directory = sys_get_temp_dir().'/moonrise-factory-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $aws = FakeAwsServer::start($directory);
        $stream = fopen('php://memory', 'w+');

        try {
            $aws->putParameters(['/moonrise/m0/live-release' => '42']);
            config()->set('moonrise.ecs.agent_uri', $aws->url('/agent'));
            config()->set('moonrise.ecs.metadata_uri', $aws->url('/metadata'));
            config()->set('moonrise.drain.state_path', $directory);
            $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', false);
            $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_FULL_URI', $aws->url('/creds'));
            $this->setEnvironment('AWS_ENDPOINT_URL', $aws->url());
            $this->app->instance(LogLine::class, new LogLine($stream));
            touch($directory.'/consumer-ready');
            file_put_contents($directory.'/worker.pid', (string) getmypid());
            config()->set('moonrise.drain.worker_pid_file', $directory.'/worker.pid');

            $this->app->make(DrainCoordinator::class)->tick(CarbonImmutable::now());

            rewind($stream);
            $this->assertSame(
                ['moonrise' => 'worker-ready', 'release' => 42, 'task' => 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-fake/0123456789abcdef'],
                json_decode(trim((string) stream_get_contents($stream)), true),
            );
        } finally {
            $aws->stop();
            exec('rm -rf '.escapeshellarg($directory));
        }
    }

    private function setEnvironment(string $name, string|false $value): void
    {
        $this->savedEnvironment[$name] ??= getenv($name);
        putenv($value === false ? $name : "{$name}={$value}");
    }
}
