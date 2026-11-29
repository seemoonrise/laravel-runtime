<?php

// Laravel's handler for class jobs, telling JobLines the moment a delivery really runs: Laravel resolves it only
// after its own checks (tries, retry time, and in Laravel 13 a crash counted as an exception) have let the delivery
// through, so a job line's start is written from here rather than guessed at JobProcessing. Installed only where the
// app has not bound a handler of its own, and built from the handler Laravel would build (contextual bindings and
// all), so only the start line changes.

namespace Moonrise\Runtime\Queue;

use Illuminate\Container\Container as BuildingContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;

final class LinedCallQueuedHandler extends CallQueuedHandler
{
    /** Binds this handler in Laravel's place, leaving alone one the app bound itself. */
    public static function installUnlessTheAppHasItsOwn(Container $container): void
    {
        if ($container->bound(CallQueuedHandler::class)) {
            return;
        }

        $container->bind(CallQueuedHandler::class, static fn (BuildingContainer $app): self => self::taking($app->build(CallQueuedHandler::class)));
    }

    /** Whether Laravel would hand class jobs to this handler: checked once every provider has had its say. */
    public static function isInstalledIn(Container $container): bool
    {
        return $container->make(CallQueuedHandler::class) instanceof self;
    }

    /** Laravel's handler, as the container built it for CallQueuedHandler, under this class. */
    private static function taking(CallQueuedHandler $laravels): self
    {
        return new self($laravels->dispatcher, $laravels->container);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function call(Job $job, array $data)
    {
        $this->container->make(JobLines::class)->running($job);

        return parent::call($job, $data);
    }
}
