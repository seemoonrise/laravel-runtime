<?php

// A throwaway Laravel app on disk for tests that need real worker processes (queue:work, horizon:work, Horizon's
// master, moonrise:work, the drain loop). Each instance has its own directory: SQLite database, file cache,
// Moonrise state directory and job ledger, so tests can run in parallel. Redis, when used, gets a unique prefix.

namespace Moonrise\Runtime\Tests\Support\WorkerApp;

use Laravel\Horizon\HorizonServiceProvider;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\Processes;

final class WorkerApp
{
    /** @var list<BackgroundProcess> */
    private array $started = [];

    private function __construct(public readonly string $directory, public readonly string $redisPrefix) {}

    /** @param array<string, mixed> $config dot-notation overrides */
    public static function create(array $config = []): self
    {
        $app = new self(sys_get_temp_dir().'/moonrise-worker-app-'.bin2hex(random_bytes(6)), 'moonrise-test-'.bin2hex(random_bytes(4)).':');
        $app->scaffold($config);

        return $app;
    }

    public function path(string $relative = ''): string
    {
        return rtrim($this->directory.'/'.$relative, '/');
    }

    public function statePath(string $relative = ''): string
    {
        return $this->path('state'.($relative === '' ? '' : "/{$relative}"));
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public function artisan(array $arguments, array $environment = []): array
    {
        return Processes::run([PHP_BINARY, $this->path('artisan'), ...$arguments], $this->environment($environment), $this->directory, 60);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public function startArtisan(array $arguments, array $environment = [], bool $groupLeader = false): BackgroundProcess
    {
        return $this->startCommand([PHP_BINARY, $this->path('artisan'), ...$arguments], $environment, $groupLeader);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function startCommand(array $command, array $environment = [], bool $groupLeader = false): BackgroundProcess
    {
        $prefix = $this->path('logs/'.count($this->started));
        $process = Processes::start($command, $this->environment($environment), $this->directory, $prefix, $groupLeader);
        $this->started[] = $process;

        return $process;
    }

    /** Creates the database queue's tables, and checks they exist: a failing closure command can still exit 0. */
    public function migrate(): void
    {
        $result = $this->artisan(['moonrise-test:migrate']);
        $tables = (new \PDO('sqlite:'.$this->path('database/database.sqlite')))
            ->query("select name from sqlite_master where type = 'table' and name in ('jobs', 'failed_jobs')")
            ->fetchAll(\PDO::FETCH_COLUMN);

        if (count($tables) !== 2) {
            throw new \RuntimeException("The queue tables were not created:\n{$result['stdout']}{$result['stderr']}");
        }
    }

    /** @param array<string, string> $options dispatch options: connection, queue, seconds, behaviour, delay, tries */
    public function dispatch(string $id, array $options = []): void
    {
        $arguments = ['moonrise-test:dispatch', $id];

        foreach ($options as $name => $value) {
            $arguments[] = "--{$name}={$value}";
        }

        $result = $this->artisan($arguments);

        if ($result['exit'] !== 0) {
            throw new \RuntimeException("Dispatching {$id} failed:\n{$result['stderr']}{$result['stdout']}");
        }
    }

    /** @return array{pid: int, at: float}|null */
    public function ledger(string $id, string $event): ?array
    {
        $file = $this->path("storage/ledger/{$id}.{$event}");

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    public function waitFor(callable $condition, float $timeoutSeconds = 20): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(25_000);
        }

        return false;
    }

    /**
     * The environment every process of this app starts with, plus $extra.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public function environment(array $extra = []): array
    {
        return $extra + [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->directory,
            'MOONRISE_STATE_PATH' => $this->statePath(),
            'MOONRISE_WORKER_PID_FILE' => $this->statePath('worker.pid'),
        ];
    }

    public function destroy(): void
    {
        foreach ($this->started as $process) {
            $process->killGroup();
        }

        $this->killTheWorkerGroup();

        $this->forgetRedisKeys();
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    /** bin/moonrise-worker starts the worker as its own process-group leader, so killing the entrypoint misses it. */
    private function killTheWorkerGroup(): void
    {
        $pid = (int) @file_get_contents($this->statePath('worker.pid'));

        if ($pid > 1) {
            @posix_kill(-$pid, SIGKILL);
            @posix_kill($pid, SIGKILL);
        }
    }

    /** @param array<string, mixed> $config */
    private function scaffold(array $config): void
    {
        foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/views', 'storage/ledger', 'database', 'state', 'logs'] as $directory) {
            mkdir($this->path($directory), recursive: true);
        }

        touch($this->path('database/database.sqlite'));
        $autoload = dirname(__DIR__, 3).'/vendor/autoload.php';
        file_put_contents($this->path('artisan'), str_replace('{{autoload}}', $autoload, (string) file_get_contents(__DIR__.'/artisan.stub')));
        chmod($this->path('artisan'), 0755);

        file_put_contents($this->path('settings.json'), json_encode([
            'providers' => [HarnessConfigServiceProvider::class, MoonriseServiceProvider::class, HorizonServiceProvider::class, TestCommandsServiceProvider::class],
            'config' => $config + $this->defaultConfig(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> */
    private function defaultConfig(): array
    {
        return [
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'logging.default' => 'stderr',
            'database.default' => 'worker',
            'database.connections.worker' => ['driver' => 'sqlite', 'database' => $this->path('database/database.sqlite'), 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 5000],
            'database.redis.client' => 'phpredis',
            'database.redis.options' => ['prefix' => $this->redisPrefix],
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => (int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13)],
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'database', 'connection' => 'worker', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false],
            'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null, 'after_commit' => false],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'worker', 'table' => 'failed_jobs'],
            'cache.default' => 'file',
            'cache.stores.file' => ['driver' => 'file', 'path' => $this->path('storage/framework/cache/data'), 'lock_path' => $this->path('storage/framework/cache/data')],
            'horizon.prefix' => $this->redisPrefix.'horizon:',
            'horizon.use' => 'default',
            'horizon.defaults' => [],
            'horizon.environments' => array_fill_keys(['workbench', 'testing', 'local', 'production'], ['thumbnails' => [
                'connection' => 'redis',
                'queue' => ['default'],
                'balance' => false,
                'maxProcesses' => 1,
                'minProcesses' => 1,
                'tries' => 3,
                'sleep' => 1,
                'timeout' => 60,
                'workersName' => 'thumbnails-pool',
            ]]),
        ];
    }

    private function forgetRedisKeys(): void
    {
        if (! class_exists(\Redis::class)) {
            return;
        }

        try {
            $redis = new \Redis;
            $redis->connect('127.0.0.1', 6379, 0.5);
            $redis->select((int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13));

            foreach ($redis->keys($this->redisPrefix.'*') ?: [] as $key) {
                $redis->del($key);
            }
        } catch (\Throwable) {
        }
    }
}
