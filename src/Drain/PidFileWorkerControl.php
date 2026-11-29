<?php

// WorkerControl for one task's Horizon, whose master pid the container entrypoint wrote down. The entrypoint starts
// Horizon as a process-group leader, so its supervisors and workers share the master's group. SIGTERM goes to the
// master, which shuts its supervisors and workers down gracefully. "Running" means anything left in that group:
// the master only waits as long as its longest supervisor timeout, so workers can outlive it.

namespace Moonrise\Runtime\Drain;

use RuntimeException;

final readonly class PidFileWorkerControl implements WorkerControl
{
    public function __construct(private string $pidFile) {}

    public function stop(): void
    {
        $pid = $this->masterPid();

        if ($pid === null || ! posix_kill($pid, 0)) {
            return;
        }

        if (! posix_kill($pid, SIGTERM)) {
            throw new RuntimeException("Moonrise: could not stop worker {$pid}: ".posix_strerror(posix_get_last_error()));
        }
    }

    public function isRunning(): bool
    {
        $pid = $this->masterPid();

        if ($pid === null) {
            return false;
        }

        return posix_kill($pid, 0) || posix_kill(-$pid, 0);
    }

    private function masterPid(): ?int
    {
        if (! is_file($this->pidFile)) {
            return null;
        }

        $pid = (int) trim((string) file_get_contents($this->pidFile));

        return $pid > 1 ? $pid : null;
    }
}
