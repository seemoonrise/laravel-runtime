<?php

// The files a worker task's consumers and its drain coordinator share for activity-based protection (M3-D15), in
// the state directory (moonrise.drain.state_path, /tmp/moonrise):
//   gate.lock        a consumer decides to pop under a SHARED flock; the coordinator drops protection under an
//                    EXCLUSIVE one, so the two never interleave
//   gate.json        {"protectedUntil": <unix seconds>}: only the protection ECS confirmed; absent or unreadable
//                    means unprotected (never claims more than ECS gave)
//   busy/{pid}.lock  a consumer's busy marker: an exclusive flock held from just before its pop until JobAttempted;
//                    a process that dies releases it with the kernel
//   want/{pid}       a consumer asks for protection
//   last-activity    when a job last ended, for the coordinator's idle grace
// One instance per process; it remembers this process's busy-marker handle.

namespace Moonrise\Runtime\Drain;

use Carbon\CarbonImmutable;
use RuntimeException;

final class ProtectionGate
{
    /** @var resource|null */
    private $busyMarker = null;

    public function __construct(private readonly string $directory) {}

    /**
     * @template T
     *
     * @param  callable(): T  $decide
     * @return T
     */
    public function withSharedLock(callable $decide): mixed
    {
        return $this->locked(LOCK_SH, $decide);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $decide
     * @return T
     */
    public function withExclusiveLock(callable $decide): mixed
    {
        return $this->locked(LOCK_EX, $decide);
    }

    public function protectedUntil(): ?CarbonImmutable
    {
        $state = json_decode((string) @file_get_contents($this->path('gate.json')), true);
        $until = is_array($state) ? ($state['protectedUntil'] ?? null) : null;

        return is_int($until) || is_float($until) ? CarbonImmutable::createFromTimestamp($until) : null;
    }

    /** The coordinator only: under the exclusive lock, and only what ECS confirmed (null: unprotected). */
    public function recordProtectedUntil(?CarbonImmutable $until): void
    {
        $this->writeAtomically('gate.json', json_encode(['protectedUntil' => $until === null ? null : (float) $until->format('U.u')]));
    }

    public function takeBusyMarker(): void
    {
        if ($this->busyMarker !== null) {
            return;
        }

        $handle = fopen($this->ensureDirectory('busy').'/'.getmypid().'.lock', 'c');

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException('Moonrise: another process holds this process\'s busy marker.');
        }

        $this->busyMarker = $handle;
    }

    /** Lets go of this process's busy marker, if held. After a job, the end of the job counts as activity. */
    public function releaseBusyMarker(bool $afterJob): void
    {
        if ($this->busyMarker === null) {
            return;
        }

        if ($afterJob) {
            $this->writeAtomically('last-activity', (string) CarbonImmutable::now()->format('U.u'));
        }

        flock($this->busyMarker, LOCK_UN);
        fclose($this->busyMarker);
        $this->busyMarker = null;
    }

    public function holdsBusyMarker(): bool
    {
        return $this->busyMarker !== null;
    }

    /** The coordinator: is any consumer's busy flock held right now? Markers of processes that are gone are tidied. */
    public function anyBusyMarkerHeld(): bool
    {
        $held = false;

        foreach (glob($this->path('busy/*.lock')) ?: [] as $file) {
            $held = $this->isHeld($file) || $held;
        }

        return $held;
    }

    public function leaveWant(): void
    {
        touch($this->ensureDirectory('want').'/'.getmypid());
    }

    public function hasWants(): bool
    {
        return (glob($this->path('want/*')) ?: []) !== [];
    }

    public function clearWants(): void
    {
        foreach (glob($this->path('want/*')) ?: [] as $file) {
            @unlink($file);
        }
    }

    public function lastActivity(): ?CarbonImmutable
    {
        $at = @file_get_contents($this->path('last-activity'));

        return is_numeric($at) ? CarbonImmutable::createFromTimestamp((float) $at) : null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $decide
     * @return T
     */
    private function locked(int $mode, callable $decide): mixed
    {
        $handle = fopen($this->ensureDirectory().'/gate.lock', 'c');
        flock($handle, $mode);

        try {
            return $decide();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function isHeld(string $file): bool
    {
        $handle = fopen($file, 'c');

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return true;
        }

        $this->forgetIfOwnerIsGone($file);
        flock($handle, LOCK_UN);
        fclose($handle);

        return false;
    }

    private function forgetIfOwnerIsGone(string $file): void
    {
        $pid = (int) basename($file, '.lock');

        if ($pid > 0 && $pid !== getmypid() && ! posix_kill($pid, 0)) {
            @unlink($file);
        }
    }

    private function writeAtomically(string $name, string $content): void
    {
        $temporary = $this->ensureDirectory().'/.'.$name.'.'.getmypid();
        file_put_contents($temporary, $content);
        rename($temporary, $this->path($name));
    }

    private function ensureDirectory(string $relative = ''): string
    {
        $directory = $this->path($relative);

        if (! is_dir($directory)) {
            @mkdir($directory, 0700, recursive: true);
        }

        return $directory;
    }

    private function path(string $relative): string
    {
        return rtrim($this->directory.'/'.$relative, '/');
    }
}
