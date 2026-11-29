<?php

// The worker events the protection gate listens to (M3-D15):
//   JobAttempted   the ONLY event that lets this process's busy marker go, and only for the job the protected pop
//                  returned: it fires last, in Worker::process()'s finally, after the handler returned and after the
//                  reservation was released or failed (Laravel 12 Worker.php:488-496, Laravel 13 Worker.php:651-661).
//                  JobFailed fires as soon as a handler calls fail(), which does not stop it; JobExceptionOccurred
//                  fires before the reservation is released. SyncQueue fires JobAttempted for every sync child an
//                  outer job runs (Laravel 12 SyncQueue.php:124-139,190-193; Laravel 13 SyncQueue.php:219-234,285-288),
//                  and dispatchSync() of a queued job goes there (Laravel 12 Bus/Dispatcher.php:93-98, Laravel 13
//                  :100-105): those are ignored, or protection could drop while the outer job still runs.
//   WorkerStarting checks by reflection that the pop callback registered for the worker's own name is Moonrise's
//                  ProtectedPop, and stops the worker otherwise; it also tells the callback which connection it pops.

namespace Moonrise\Runtime\Queue;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Worker;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Queue\Exceptions\PopCallbackNotMoonrises;
use ReflectionProperty;

final readonly class ActivityListener
{
    public function __construct(
        private ProtectionGate $gate,
        private ProtectedPop $pop,
    ) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobAttempted::class, $this->jobAttempted(...));
        $events->listen(WorkerStarting::class, $this->workerStarting(...));
    }

    public function jobAttempted(JobAttempted $event): void
    {
        if (! $this->pop->isThePoppedJob($event->connectionName, $event->job)) {
            return;
        }

        $this->pop->forgetPoppedJob();
        $this->gate->releaseBusyMarker(afterJob: true);
    }

    public function workerStarting(WorkerStarting $event): void
    {
        $name = (string) $event->workerOptions->name;

        if (self::registeredFor($name) !== $this->pop) {
            throw PopCallbackNotMoonrises::forWorker($name);
        }

        $this->pop->useConnection($event->connectionName);
    }

    /** The callback Worker::popUsing() stored for this name, if any (a protected static on Laravel's Worker). */
    public static function registeredFor(string $name): mixed
    {
        return (new ReflectionProperty(Worker::class, 'popCallbacks'))->getValue()[$name] ?? null;
    }
}
