<?php

// Feature tests for the edge secret under M4: an app deployed behind the edge (MOONRISE_RELEASE and an edge address: MOONRISE_PRIMARY_DOMAIN, or an older environment's MOONRISE_PUBLIC_URL) without a usable secret refuses requests with 503 instead of serving unverified, its health check still answering, while a release alone (an app's own tests) changes nothing; either of M4-D10's two accepted slots (MOONRISE_EDGE_SECRET, MOONRISE_EDGE_SECRET_PREVIOUS) is enough on its own; a bref-ssm: reference that was never resolved is no secret, so its literal text never opens the app; and the presented secret is taken off the request before the app runs, so neither the app nor a log line ever holds it.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class EdgeSecretTest extends TestCase
{
    private const string SECRET = 'edge-secret-that-must-never-be-logged';

    private string $log;

    protected function defineEnvironment($app): void
    {
        $this->log = tempnam(sys_get_temp_dir(), 'moonrise-edge-log-');
        $app['config']->set('logging.default', 'single');
        $app['config']->set('logging.channels.single.path', $this->log);
        $app['config']->set('moonrise.release', '7');
        $app['config']->set('moonrise.edge.secret', self::SECRET);
        $app['config']->set('moonrise.edge.primary_domain', 'a.example.com');
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        unset($_SERVER['HTTP_X_MOONRISE_EDGE']);

        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        Route::get('/dashboard', fn () => 'ok');
        Route::get('/up', fn () => 'healthy');
        Route::get('/echo', fn (Request $request) => response()->json(['headers' => $request->headers->all(), 'server' => $request->server->all()]));
        Route::get('/boom', fn () => throw new RuntimeException('the app failed after the edge check'));
    }

    #[Test]
    public function a_deployed_app_without_an_edge_secret_refuses_requests_with_503(): void
    {
        config()->set('moonrise.edge.secret', null);

        $this->get('/dashboard')->assertServiceUnavailable();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'anything'])->assertServiceUnavailable();
        $this->get('/up')->assertOk()->assertSee('healthy');
    }

    #[Test]
    public function a_deployed_m2_or_m3_shaped_app_without_its_secret_refuses_too(): void
    {
        config()->set('moonrise.edge.secret', null);
        config()->set('moonrise.edge.primary_domain', null);
        config()->set('moonrise.edge.public_url', 'https://d111.cloudfront.net');

        $this->get('/dashboard')->assertServiceUnavailable();
    }

    #[Test]
    public function a_release_with_no_edge_address_is_not_behind_the_edge_and_is_left_alone(): void
    {
        config()->set('moonrise.edge.secret', null);
        config()->set('moonrise.edge.primary_domain', null);

        $this->get('/dashboard')->assertOk();
    }

    #[Test]
    public function an_unresolved_ssm_reference_is_no_secret_and_its_text_never_opens_the_app(): void
    {
        config()->set('moonrise.edge.secret', 'bref-ssm:/moonrise/abc123/edge-secret');

        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'bref-ssm:/moonrise/abc123/edge-secret'])->assertServiceUnavailable();
    }

    #[Test]
    public function either_accepted_slot_is_enough_on_its_own(): void
    {
        config()->set('moonrise.edge.secret', null);
        config()->set('moonrise.edge.previous_secret', 'slot-b-secret');

        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-b-secret'])->assertOk();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-a-secret'])->assertForbidden();
        $this->get('/dashboard')->assertForbidden();
    }

    #[Test]
    public function both_slots_are_accepted_around_a_rotation(): void
    {
        config()->set('moonrise.edge.secret', 'slot-b-secret');
        config()->set('moonrise.edge.previous_secret', 'slot-a-secret');

        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-a-secret'])->assertOk();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-b-secret'])->assertOk();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-a-secretX'])->assertForbidden();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => 'slot-a-secre'])->assertForbidden();
    }

    #[Test]
    public function the_presented_secret_never_reaches_the_app(): void
    {
        $_SERVER['HTTP_X_MOONRISE_EDGE'] = self::SECRET;

        $response = $this->get('/echo', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertOk();

        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $this->assertArrayNotHasKey('HTTP_X_MOONRISE_EDGE', $_SERVER);
    }

    #[Test]
    public function no_log_line_ever_holds_the_secret(): void
    {
        $this->get('/boom', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertServerError();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => self::SECRET.'-wrong'])->assertForbidden();
        $this->get('/dashboard', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertOk();

        $logged = (string) file_get_contents($this->log);
        $this->assertStringContainsString('the app failed after the edge check', $logged, 'The failure was logged.');
        $this->assertStringNotContainsString(self::SECRET, $logged);
    }

    #[Test]
    public function the_check_runs_once_when_an_app_also_adds_it_to_a_route(): void
    {
        Route::middleware(VerifyEdgeOrigin::class)->get('/twice', fn () => 'ok');

        $this->get('/twice', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertOk();
        $this->get('/twice')->assertForbidden();
    }
}
