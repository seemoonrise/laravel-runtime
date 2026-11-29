<?php

// A process started by Processes::start: its pid, signals, and its exit code once it ends. Output goes to files,
// so a chatty worker can never block on a full pipe.

namespace Moonrise\Runtime\Tests\Support;

use RuntimeException;

final class BackgroundProcess
{
    private ?int $exitCode = null;

    /** @param resource $handle */
    public function __construct(
        private $handle,
        public readonly int $pid,
        public readonly string $stdoutFile,
        public readonly string $stderrFile,
    ) {}

    public function isRunning(): bool
    {
        return $this->poll() === null;
    }

    public function signal(int $signal): void
    {
        posix_kill($this->pid, $signal);
    }

    public function wait(float $timeoutSeconds = 30): int
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (($exitCode = $this->poll()) === null) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Process {$this->pid} did not exit in {$timeoutSeconds} s.\n".$this->stderr());
            }

            usleep(20_000);
        }

        return $exitCode;
    }

    /** Kills it and every process left in its group (a worker started as a group leader), and waits until it is gone. */
    public function killGroup(): void
    {
        @posix_kill(-$this->pid, SIGKILL);
        @posix_kill($this->pid, SIGKILL);
        $deadline = microtime(true) + 5;

        while ($this->poll() === null && microtime(true) < $deadline) {
            usleep(10_000);
        }
    }

    public function stdout(): string
    {
        return (string) @file_get_contents($this->stdoutFile);
    }

    public function stderr(): string
    {
        return (string) @file_get_contents($this->stderrFile);
    }

    private function poll(): ?int
    {
        if ($this->exitCode !== null) {
            return $this->exitCode;
        }

        $status = proc_get_status($this->handle);

        if ($status['running']) {
            return null;
        }

        $this->exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        proc_close($this->handle);

        return $this->exitCode;
    }
}
