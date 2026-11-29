<?php

// Registers M6-D1's named bindings in config where the app has no entry of that name: database.connections.{name}
// (from the app's own mysql or pgsql connection, with this resource's endpoint and credentials), database.redis.{name}
// (from the app's default Redis connection, with this cache's URL and token) and filesystems.disks.{name} (an S3 disk
// on this bucket, signed with the task or function role). An app's own entry always wins, and Laravel's structural
// Redis keys (client, options, clusters) are never written.

namespace Moonrise\Runtime\Resources;

use Illuminate\Contracts\Config\Repository as Config;

final readonly class RegisterBindings
{
    /** Laravel's structural keys under database.redis: never a connection's name. */
    public const array REDIS_KEYS = ['client', 'options', 'clusters'];

    /** Where the default connection's address and credentials live; none of them may reach another binding. */
    private const array DATABASE_ADDRESS = ['url', 'host', 'port', 'database', 'username', 'password', 'unix_socket', 'read', 'write', 'sticky'];

    private const array REDIS_ADDRESS = ['url', 'host', 'port', 'username', 'password', 'database', 'scheme', 'path'];

    public function __construct(private Config $config) {}

    public function register(ResourceBindings $bindings): void
    {
        foreach ($bindings->databases as $name => $database) {
            $this->addIfAbsent("database.connections.{$name}", fn () => $this->databaseConnection($database));
        }

        foreach ($bindings->caches as $name => $cache) {
            $this->addRedisIfAbsent($name, $cache);
        }

        foreach ($bindings->buckets as $name => $bucket) {
            $this->addIfAbsent("filesystems.disks.{$name}", fn () => $this->disk($bucket));
        }
    }

    /** @param array{url: string, password: ?string} $cache */
    private function addRedisIfAbsent(string $name, array $cache): void
    {
        if (in_array($name, self::REDIS_KEYS, true)) {
            return;
        }

        $this->addIfAbsent("database.redis.{$name}", fn () => $this->redisConnection($cache));
    }

    private function addIfAbsent(string $key, \Closure $entry): void
    {
        if ($this->config->has($key)) {
            return;
        }

        $this->config->set($key, $entry());
    }

    /**
     * @param  array{driver: string, host: string, port: string, database: string, username: string, password: string}  $database
     * @return array<string, mixed>
     */
    private function databaseConnection(array $database): array
    {
        $template = (array) $this->config->get("database.connections.{$database['driver']}", ['driver' => $database['driver']]);

        return [...array_diff_key($template, array_flip(self::DATABASE_ADDRESS)), ...$database, 'url' => null];
    }

    /**
     * @param  array{url: string, password: ?string}  $cache
     * @return array<string, mixed>
     */
    private function redisConnection(array $cache): array
    {
        $template = (array) $this->config->get('database.redis.default', []);

        return [...array_diff_key($template, array_flip(self::REDIS_ADDRESS)), 'url' => $cache['url'], 'password' => $cache['password']];
    }

    /** @return array<string, mixed> */
    private function disk(string $bucket): array
    {
        return [
            'driver' => 's3',
            'bucket' => $bucket,
            'region' => $this->config->get('moonrise.aws.region'),
            'throw' => false,
            'report' => false,
        ];
    }
}
