<?php

// Whether this worker task was asked to stop: a SIGTERM or SIGINT the entrypoint recorded as its marker, or one this drain loop received itself.

namespace Moonrise\Runtime\Drain;

/**
 * The entrypoint's trap writes the marker before it passes the signal on to the worker, so a loop that sees the
 * workers gone and then reads the marker knows whether the stop was asked for (a clean stop, exit 0) or the workers
 * died on their own (exit 1). The entrypoint clears the marker before a worker starts.
 */
final class StopRequest
{
    /** The marker's file name in MOONRISE_STATE_PATH, as bin/moonrise-worker writes it. */
    public const string MARKER = 'stop-requested';

    private bool $requested = false;

    public function __construct(private readonly string $markerPath) {}

    public static function in(string $statePath): self
    {
        return new self(rtrim($statePath, '/').'/'.self::MARKER);
    }

    /** A signal to the drain loop itself: recorded here, and in the marker for anything reading it later. */
    public function request(): void
    {
        $this->requested = true;
        $directory = dirname($this->markerPath);

        if (is_dir($directory) || @mkdir($directory, 0777, true)) {
            @touch($this->markerPath);
        }
    }

    public function isRequested(): bool
    {
        return $this->requested || is_file($this->markerPath);
    }
}
