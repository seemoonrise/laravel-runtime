<?php

// Feature tests for installing LinedCallQueuedHandler: it takes Laravel's handler's place, built as Laravel's would be
// (contextual bindings included), unless the app bound its own.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\CallQueuedHandler;
use Moonrise\Runtime\Queue\LinedCallQueuedHandler;
use Moonrise\Runtime\Tests\Support\Queue\AppsOwnCallQueuedHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

final class LinedCallQueuedHandlerTest extends TestCase
{
    #[Test]
    public function it_takes_laravels_handlers_place(): void
    {
        LinedCallQueuedHandler::installUnlessTheAppHasItsOwn($this->app);

        $this->assertInstanceOf(LinedCallQueuedHandler::class, $this->app->make(CallQueuedHandler::class));
        $this->assertTrue(LinedCallQueuedHandler::isInstalledIn($this->app));
    }

    #[Test]
    public function it_is_built_with_what_the_app_gives_laravels_handler(): void
    {
        $dispatcher = new BusDispatcher($this->app);
        $this->app->when(CallQueuedHandler::class)->needs(Dispatcher::class)->give(fn () => $dispatcher);

        LinedCallQueuedHandler::installUnlessTheAppHasItsOwn($this->app);
        $handler = $this->app->make(CallQueuedHandler::class);

        $this->assertInstanceOf(LinedCallQueuedHandler::class, $handler);
        $this->assertSame($dispatcher, (new ReflectionProperty(CallQueuedHandler::class, 'dispatcher'))->getValue($handler));
    }

    #[Test]
    public function a_handler_the_app_bound_is_left_alone(): void
    {
        $this->app->bind(CallQueuedHandler::class, AppsOwnCallQueuedHandler::class);

        LinedCallQueuedHandler::installUnlessTheAppHasItsOwn($this->app);

        $this->assertInstanceOf(AppsOwnCallQueuedHandler::class, $this->app->make(CallQueuedHandler::class));
        $this->assertFalse(LinedCallQueuedHandler::isInstalledIn($this->app));
    }
}
