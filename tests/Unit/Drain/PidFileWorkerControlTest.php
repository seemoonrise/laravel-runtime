<?php

// Unit tests for PidFileWorkerControl, against real processes. Horizon's master waits only as long as its longest
// supervisor timeout before exiting, so its supervisors and workers can outlive it; "running" therefore means
// anything left in the master's process group, not just the master itself.

namespace Moonrise\Runtime\Tests\Unit\Drain;

use Moonrise\Runtime\Drain\PidFileWorkerControl;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class PidFileWorkerControlTest extends TestCase
{
    private string $directory;

    private ?Process $master = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-worker-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->killGroup();
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    #[Test]
    public function stopping_sends_sigterm_to_the_master_in_the_pid_file(): void
    {
        $this->startMaster();

        $this->control()->stop();

        $this->assertTrue($this->waitFor(fn () => is_file($this->termMarker())), 'The master never received SIGTERM.');
    }

    #[Test]
    public function the_workers_are_running_until_the_master_exits(): void
    {
        $this->startMaster();
        $this->assertTrue($this->control()->isRunning());

        $this->control()->stop();
        $this->master->wait();

        $this->assertFalse($this->control()->isRunning());
    }

    #[Test]
    public function an_orphaned_worker_from_the_masters_group_still_counts_as_running(): void
    {
        $this->startMaster(orphanSeconds: 5);

        $this->control()->stop();
        $this->master->wait();

        $this->assertFalse(posix_kill($this->masterPid(), 0), 'The master itself should be gone.');
        $this->assertTrue($this->control()->isRunning(), 'A process left in the group must keep the task draining.');
    }

    #[Test]
    public function without_a_pid_file_there_is_nothing_to_stop_or_wait_for(): void
    {
        $this->control()->stop();

        $this->assertFalse($this->control()->isRunning());
    }

    private function control(): PidFileWorkerControl
    {
        return new PidFileWorkerControl($this->pidFile());
    }

    /** Starts a stand-in for Horizon's master as a process-group leader, optionally leaving an orphan behind on exit. */
    private function startMaster(int $orphanSeconds = 0): void
    {
        $script = <<<'PHP'
            [, $pidFile, $termMarker, $orphanSeconds] = $argv;
            posix_setsid();
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () use ($termMarker, $orphanSeconds) {
                file_put_contents($termMarker, 'term');
                if ((int) $orphanSeconds > 0) {
                    $devNull = [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']];
                    proc_open(['sleep', $orphanSeconds], $devNull, $pipes);
                }
                exit(0);
            });
            file_put_contents($pidFile, (string) getmypid());
            sleep(10);
            PHP;

        $this->master = new Process([PHP_BINARY, '-r', $script, $this->pidFile(), $this->termMarker(), (string) $orphanSeconds]);
        $this->master->start();

        $this->assertTrue($this->waitFor(fn () => is_file($this->pidFile())), 'The master never wrote its pid file.');
    }

    private function masterPid(): int
    {
        return (int) file_get_contents($this->pidFile());
    }

    private function killGroup(): void
    {
        if (! is_file($this->pidFile())) {
            return;
        }

        posix_kill(-$this->masterPid(), SIGKILL);
        $this->master?->stop(0);
    }

    private function waitFor(callable $condition): bool
    {
        $deadline = microtime(true) + 3;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(20_000);
        }

        return false;
    }

    private function pidFile(): string
    {
        return $this->directory.'/worker.pid';
    }

    private function termMarker(): string
    {
        return $this->directory.'/terminated';
    }
}
