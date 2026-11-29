<?php

// The worker test harness itself: its config must really apply, or real-process tests would run against defaults
// (Redis database 0 with Laravel's default prefixes, which other local apps may share).

namespace Moonrise\Runtime\Tests\Integration;

use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkerAppTest extends TestCase
{
    private WorkerApp $app;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
    }

    protected function tearDown(): void
    {
        $this->app->destroy();
    }

    #[Test]
    public function its_own_database_redis_and_horizon_settings_apply(): void
    {
        $this->assertSame('worker', $this->config('database.default'));
        $this->assertSame(13, $this->config('database.redis.default.database'));
        $this->assertSame($this->app->redisPrefix, $this->config('database.redis.options.prefix'));
        $this->assertSame($this->app->redisPrefix.'horizon:', $this->config('horizon.prefix'));
        $this->assertSame('thumbnails-pool', $this->config('horizon.environments.'.$this->config('app.env').'.thumbnails.workersName'));
    }

    private function config(string $key): mixed
    {
        $result = $this->app->artisan(['moonrise-test:config', $key]);

        return json_decode(trim($result['stdout']), true) ?? trim($result['stdout'].$result['stderr']);
    }
}
