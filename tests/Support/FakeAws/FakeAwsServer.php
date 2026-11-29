<?php

// Starts router.php under `php -S` on a free loopback port for one test, with its own state directory, and reads
// back what it was asked. Each test gets its own server, so the suite can run in parallel.

namespace Moonrise\Runtime\Tests\Support\FakeAws;

use RuntimeException;
use Symfony\Component\Process\Process;

final class FakeAwsServer
{
    private Process $process;

    private function __construct(
        public readonly string $stateDirectory,
        public readonly int $port,
    ) {}

    public static function start(string $stateDirectory): self
    {
        $server = new self($stateDirectory, self::freePort());
        $server->launch();

        return $server;
    }

    public function url(string $path = ''): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /** @param array<string, string> $parameters name => value */
    public function putParameters(array $parameters): void
    {
        $this->writeState('ssm.json', $parameters);
    }

    /** @param array{mode?: string, busy_dir?: string} $agent */
    public function configureAgent(array $agent): void
    {
        $this->writeState('ecs.json', $agent);
    }

    /**
     * Objects already in the fake S3, as "bucket/key" => content.
     *
     * @param  array<string, string>  $objects
     */
    public function putObjects(array $objects): void
    {
        $this->writeState('s3.json', array_map(fn (string $content) => ['body' => base64_encode($content), 'headers' => ['x-amz-checksum-sha256' => base64_encode(hash('sha256', $content, true))]], $objects));
    }

    /**
     * Refuses these operations on these buckets with 403 AccessDenied.
     *
     * @param  list<string>  $buckets
     * @param  list<string>  $operations  PutObject and/or HeadObject
     */
    public function denyBuckets(array $buckets, array $operations = ['PutObject']): void
    {
        $this->writeState('s3-denied.json', array_fill_keys($buckets, $operations));
    }

    /** @return array<string, array{body: string, headers: array<string, string>}> "bucket/key" => the stored object */
    public function objects(): array
    {
        $file = "{$this->stateDirectory}/s3.json";
        $objects = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];

        return array_map(fn (array $object) => ['body' => (string) base64_decode($object['body']), 'headers' => $object['headers']], $objects);
    }

    /** @return list<array<string, mixed>> */
    public function requests(?string $service = null): array
    {
        $file = "{$this->stateDirectory}/requests.jsonl";
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $requests = array_map(fn (string $line) => json_decode($line, true), $lines);

        return array_values(array_filter($requests, fn (array $request) => $service === null || $request['service'] === $service));
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }

    private function launch(): void
    {
        $this->process = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__.'/router.php'],
            env: ['FAKE_AWS_STATE' => $this->stateDirectory],
        );
        $this->process->disableOutput();
        $this->process->start();

        $this->waitUntilListening();
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(20_000);
        }

        throw new RuntimeException("The fake AWS server never listened on port {$this->port}.");
    }

    /** @param array<string, mixed> $content */
    private function writeState(string $file, array $content): void
    {
        file_put_contents("{$this->stateDirectory}/{$file}", json_encode($content, JSON_FORCE_OBJECT));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
