<?php

// Whether this worker task's consumers can reach their queue backend (M3-D14). A consumer proves it at its first
// loop with one round trip, size() on each of its queues, and leaves a marker file; the drain loop reads the marker
// and logs the worker-ready heartbeat. A failed round trip is retried at the next loop. Registered for Looping,
// which the worker dispatches with until(): this listener returns nothing, because false would pause the worker.

namespace Moonrise\Runtime\Drain;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\Events\Looping;
use Throwable;

final class ConsumerReadiness
{
    private bool $ready = false;

    public function __construct(
        private readonly QueueFactory $queues,
        private readonly string $markerPath,
    ) {}

    public function handle(Looping $event): void
    {
        if ($this->isReady() || ! $this->roundTripSucceeds($event->connectionName, (string) $event->queue)) {
            return;
        }

        $this->markReady();
    }

    /** True once any consumer of this task made its round trip: the marker is shared by the task's processes. */
    public function isReady(): bool
    {
        return $this->ready = $this->ready || is_file($this->markerPath);
    }

    private function roundTripSucceeds(string $connectionName, string $queues): bool
    {
        try {
            $connection = $this->queues->connection($connectionName);

            foreach (explode(',', $queues) as $queue) {
                $connection->size($queue);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function markReady(): void
    {
        $directory = dirname($this->markerPath);

        if (! is_dir($directory)) {
            @mkdir($directory, 0700, recursive: true);
        }

        $this->ready = @touch($this->markerPath);
    }
}
