<?php

// Runs a command with EXACTLY the given environment (nothing inherited from the test runner), as the platform
// would start a container or function, and returns its exit code and output.

namespace Moonrise\Runtime\Tests\Support;

use RuntimeException;

final class Processes
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public static function run(array $command, array $environment, string $workingDirectory, float $timeoutSeconds = 30): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory, $environment);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start '.implode(' ', $command));
        }

        return self::collect($process, $pipes, $timeoutSeconds);
    }

    /**
     * Starts a command in the background with exactly the given environment. With $groupLeader it leads its own
     * process group, as bin/moonrise-worker starts the worker (set -m).
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public static function start(array $command, array $environment, string $workingDirectory, string $outputPrefix, bool $groupLeader = false): BackgroundProcess
    {
        if ($groupLeader) {
            $command = [PHP_BINARY, '-r', 'posix_setpgid(0, 0); pcntl_exec($argv[1], array_slice($argv, 2));', ...$command];
        }

        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$outputPrefix}.out", 'w'], 2 => ['file', "{$outputPrefix}.err", 'w']];
        $handle = proc_open($command, $descriptors, $pipes, $workingDirectory, $environment);

        if (! is_resource($handle)) {
            throw new RuntimeException('Could not start '.implode(' ', $command));
        }

        return new BackgroundProcess($handle, proc_get_status($handle)['pid'], "{$outputPrefix}.out", "{$outputPrefix}.err");
    }

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private static function collect($process, array $pipes, float $timeoutSeconds): array
    {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        [$stdout, $stderr] = ['', ''];
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            usleep(5_000);
        } while ($status['running'] && microtime(true) < $deadline);

        if ($status['running']) {
            proc_terminate($process, SIGKILL);

            throw new RuntimeException('The process did not finish in time.');
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        proc_close($process);

        return ['exit' => $status['exitcode'], 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
