<?php

// Feature tests for VerifyEdgeOrigin: requests must arrive through Moonrise's CloudFront edge, which adds a
// secret header. Anyone calling the load balancer or API Gateway directly is turned away.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Support\Facades\Route;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class VerifyEdgeOriginTest extends TestCase
{
    private const string SECRET = 'edge-secret-for-tests';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.edge.secret', self::SECRET);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware(VerifyEdgeOrigin::class)->group(function () {
            Route::get('/dashboard', fn () => 'ok');
            Route::get('/up', fn () => 'healthy');
        });
    }

    #[Test]
    public function a_request_from_the_edge_is_let_through(): void
    {
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertOk()->assertSee('ok');
    }

    #[Test]
    public function a_request_without_the_edge_header_is_forbidden(): void
    {
        $this->get('/dashboard')->assertForbidden();
    }

    #[Test]
    public function a_request_with_the_wrong_secret_is_forbidden(): void
    {
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'guess'])->assertForbidden();
    }

    #[Test]
    public function the_previous_secret_still_works_while_cloudfront_rotates(): void
    {
        config()->set('moonrise.edge.previous_secret', 'old-edge-secret');

        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'old-edge-secret'])->assertOk();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'never-issued'])->assertForbidden();
    }

    #[Test]
    public function the_health_check_skips_the_edge_check(): void
    {
        $this->get('/up')->assertOk();
    }

    #[Test]
    public function the_check_is_off_when_no_secret_is_configured(): void
    {
        config()->set('moonrise.edge.secret', null);

        $this->get('/dashboard')->assertOk();
    }
}
