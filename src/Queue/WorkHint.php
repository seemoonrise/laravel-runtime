<?php

// Whether an unprotected consumer should ask for protection (leave a want). Yes when any of its queues has pending
// jobs (pendingSize() per queue). Otherwise once per idle-pop period: only a pop migrates due delayed jobs and expired
// reservations (Redis's pendingSize() counts neither; the database's does not count expired reservations), so an idle
// task must still pop now and then. An unreachable backend falls back to the idle period.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Queue;
use Throwable;

final class WorkHint
{
    private ?CarbonImmutable $lastIdleAsk = null;

    public function __construct(private readonly int $idlePopSeconds) {}

    /** @param list<string> $queues */
    public function worthAsking(Queue $connection, array $queues): bool
    {
        return $this->anyPending($connection, $queues) || $this->idlePeriodElapsed();
    }

    /** @param list<string> $queues */
    private function anyPending(Queue $connection, array $queues): bool
    {
        try {
            foreach ($queues as $queue) {
                if ($connection->pendingSize($queue) > 0) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private function idlePeriodElapsed(): bool
    {
        $now = CarbonImmutable::now();

        if ($this->lastIdleAsk !== null && $now->lessThan($this->lastIdleAsk->addSeconds($this->idlePopSeconds))) {
            return false;
        }

        $this->lastIdleAsk = $now;

        return true;
    }
}
