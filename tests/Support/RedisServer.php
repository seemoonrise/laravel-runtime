<?php

// Whether the local Redis the worker tests use (127.0.0.1:6379, database MOONRISE_TEST_REDIS_DATABASE or 13) answers.

namespace Moonrise\Runtime\Tests\Support;

final class RedisServer
{
    public static function isAvailable(): bool
    {
        if (! class_exists(\Redis::class)) {
            return false;
        }

        try {
            $redis = new \Redis;

            return $redis->connect('127.0.0.1', 6379, 0.5) && $redis->ping() !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
