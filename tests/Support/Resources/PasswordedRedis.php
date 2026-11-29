<?php

// Test helper: a throwaway redis-server on a free loopback port that refuses every command until AUTH with its
// password, for proving a named Redis binding carries its password. Nothing is persisted; the server stops with
// the test. Tests skip when redis-server is not installed.

namespace Moonrise\Runtime\Tests\Support\Resources;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class PasswordedRedis
{
    private function __construct(
        private readonly Process $process,
        public readonly int $port,
    ) {}

    public static function binary(): ?string
    {
        return (new ExecutableFinder)->find('redis-server');
    }

    public static function start(string $password): self
    {
        $port = self::freePort();
        $process = new Process([(string) self::binary(), '--port', (string) $port, '--bind', '127.0.0.1', '--requirepass', $password, '--save', '', '--appendonly', 'no']);
        $process->disableOutput();
        $process->start();

        $server = new self($process, $port);
        $server->waitUntilListening();

        return $server;
    }

    public function url(): string
    {
        return "redis://127.0.0.1:{$this->port}";
    }

    public function stop(): void
    {
        $this->process->stop(0);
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

        $this->stop();

        throw new RuntimeException("redis-server did not start on port {$this->port}.");
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        return $port;
    }
}
