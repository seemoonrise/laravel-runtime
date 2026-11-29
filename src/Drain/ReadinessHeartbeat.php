<?php

// The worker readiness heartbeat (M3-D14): once a consumer of this task has reached its queue backend
// (ConsumerReadiness), the drain loop logs {"moonrise":"worker-ready","release":N,"task":"<task ARN>"} exactly once.
// The control plane finds it with FilterLogEvents and counts it only for a task of the new task definition. It waits
// for the task ARN, because a heartbeat it cannot attribute to a task proves nothing.

namespace Moonrise\Runtime\Drain;

use Moonrise\Runtime\Logging\LogLine;

final class ReadinessHeartbeat
{
    private bool $announced = false;

    public function __construct(
        private readonly ConsumerReadiness $readiness,
        private readonly TaskIdentity $task,
        private readonly LogLine $log,
        private readonly int $release,
    ) {}

    public function announceOnce(): void
    {
        if ($this->announced || ! $this->readiness->isReady()) {
            return;
        }

        $arn = $this->task->taskArn();

        if ($arn === null) {
            return;
        }

        $this->log->write('worker-ready', ['release' => $this->release, 'task' => $arn]);
        $this->announced = true;
    }
}
