<?php

// Feature test for M6-D1's named Redis bindings next to a provider that boots before Moonrise's and resolves the Redis
// manager: the manager keeps the config it was built with, so the bindings are registered before any provider boots.

namespace Moonrise\Runtime\Tests\Feature\Resources;

use Illuminate\Support\Facades\Redis;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\Support\Resources\PasswordedRedis;
use Moonrise\Runtime\Tests\Support\Resources\ResolvesRedisEarly;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class EarlyRedisTest extends TestCase
{
    use SetsEnvironment;

    private ?PasswordedRedis $redis = null;

    protected function getPackageProviders($app): array
    {
        return [ResolvesRedisEarly::class, MoonriseServiceProvider::class];
    }

    protected function setUp(): void
    {
        if (PasswordedRedis::binary() !== null && class_exists(\Redis::class)) {
            $this->redis = PasswordedRedis::start('locks-token');
            $this->setEnvironmentVariables(['MOONRISE_CACHE_LOCKS_URL' => $this->redis->url(), 'MOONRISE_CACHE_LOCKS_PASSWORD' => 'locks-token']);
        }

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.redis.client', 'phpredis');
    }

    protected function tearDown(): void
    {
        $this->redis?->stop();
        $this->restoreEnvironment();

        parent::tearDown();
    }

    #[Test]
    public function a_redis_manager_resolved_before_moonrise_booted_still_knows_the_binding(): void
    {
        if ($this->redis === null) {
            $this->markTestSkipped('redis-server and phpredis are needed for the round trip.');
        }

        Redis::connection('locks')->set('probe', 'held');

        $this->assertSame('held', Redis::connection('locks')->get('probe'));
    }
}
