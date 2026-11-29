<?php

// The queue workers inside this task (and only this task): ask them to finish their jobs and exit, and tell
// whether any of them are still running.

namespace Moonrise\Runtime\Drain;

interface WorkerControl
{
    /** Finish the jobs in hand, take no more, then exit. */
    public function stop(): void;

    public function isRunning(): bool;
}
