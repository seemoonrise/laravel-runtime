<?php

// Looks at the protection gate's flocks from OTHER processes (probe-busy.php, hold-lock.php), so tests check real
// cross-process locking rather than this process's own view of it.

namespace Moonrise\Runtime\Tests\Support\Gate;

use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\Processes;
use RuntimeException;

final class GateProbe
{
    /** @return list<string> busy marker files another process holds right now */
    public static function heldBusyMarkers(string $stateDirectory): array
    {
        $result = Processes::run([PHP_BINARY, __DIR__.'/probe-busy.php', $stateDirectory], ['PATH' => (string) getenv('PATH')], $stateDirectory);

        return json_decode($result['stdout'], true) ?? throw new RuntimeException('probe failed: '.$result['stderr']);
    }

    /** Holds a flock on $file from another process for $seconds; returns once the lock is held. */
    public static function holdLock(string $file, string $mode, float $seconds): BackgroundProcess
    {
        @mkdir(dirname($file), 0700, true);
        @unlink($file.'.held');
        $process = Processes::start([PHP_BINARY, __DIR__.'/hold-lock.php', $file, $mode, (string) $seconds], ['PATH' => (string) getenv('PATH')], dirname($file), $file.'.holder');
        $deadline = microtime(true) + 5;

        while (! is_file($file.'.held')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Could not hold {$file}: ".$process->stderr());
            }

            usleep(10_000);
        }

        return $process;
    }
}
