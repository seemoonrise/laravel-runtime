<?php

// Feature tests: once Moonrise sets MOONRISE_EDGE_SECRET, every route checks the edge header without the app
// wiring anything, so a deployed app can't forget to close its load balancer and API Gateway to direct calls.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Route;
use Moonrise\Runtime\Http\AddReleaseHeader;
use Moonrise\Runtime\Http\UseCloudFrontViewerAddress;
use Moonrise\Runtime\Http\UseViewerHost;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

final class EdgeOriginIsGlobalTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/dashboard', fn () => 'ok');
        Route::get('/up', fn () => 'healthy');
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function a_route_without_any_middleware_still_refuses_direct_calls(): void
    {
        $this->get('/dashboard')->assertForbidden();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'secret-from-moonrise'])->assertOk();
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function the_load_balancer_health_check_still_gets_through(): void
    {
        $this->get('/up')->assertOk();
    }

    #[Test]
    public function the_edge_middleware_runs_first_in_m4_d7s_order(): void
    {
        $this->assertSame(
            [AddReleaseHeader::class, VerifyEdgeOrigin::class, UseCloudFrontViewerAddress::class, UseViewerHost::class],
            array_slice($this->app->make(HttpKernel::class)->getGlobalMiddleware(), 0, 4),
        );
    }

    #[Test]
    public function an_app_outside_moonrise_is_left_alone(): void
    {
        $this->get('/dashboard')->assertOk();
    }

    protected function setEdgeSecret($app): void
    {
        $app['config']->set('moonrise.edge.secret', 'secret-from-moonrise');
    }
}
