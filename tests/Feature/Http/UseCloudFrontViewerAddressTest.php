<?php

// Feature tests for the client IP behind Moonrise's edge on a customer app. It comes from CloudFront-Viewer-Address
// ("ip:port") only, and only on an edge-verified request. x-moonrise-viewer-ip (set by the control plane's own edge
// function, not by a customer environment's) is NEVER read here: on a customer app the managed origin request policy
// forwards every viewer header, so a client could send it through CloudFront with the valid edge secret and pick its
// own address. A client-sent X-Forwarded-For is never believed either.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Moonrise\Runtime\Http\UseCloudFrontViewerAddress;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

final class UseCloudFrontViewerAddressTest extends TestCase
{
    private const string SECRET = 'secret-from-moonrise';

    private const string VIEWER_IP_HEADER = 'x-moonrise-viewer-ip';

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        Route::get('/whoami', fn (Request $request) => ['ip' => $request->ip()]);
        Route::get('/up', fn (Request $request) => ['ip' => $request->ip()]);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function a_verified_request_gets_the_cloudfront_viewer_address(): void
    {
        $this->fromLoadBalancer([UseCloudFrontViewerAddress::HEADER => '203.0.113.9:46532'])
            ->assertJson(['ip' => '203.0.113.9']);
        $this->fromLoadBalancer([UseCloudFrontViewerAddress::HEADER => '2001:db8::7:443'])
            ->assertJson(['ip' => '2001:db8::7']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function the_viewer_ip_header_is_ignored_on_a_verified_request_so_a_client_cannot_pick_its_address(): void
    {
        $this->fromLoadBalancer([self::VIEWER_IP_HEADER => '198.51.100.99', UseCloudFrontViewerAddress::HEADER => '203.0.113.9:46532'])
            ->assertJson(['ip' => '203.0.113.9']);
        $this->fromLoadBalancer([self::VIEWER_IP_HEADER => '198.51.100.99'])
            ->assertJson(['ip' => '10.0.1.20']);
        $this->fromLoadBalancer([self::VIEWER_IP_HEADER => '198.51.100.99', 'X-Forwarded-For' => '198.51.100.98'])
            ->assertJson(['ip' => '10.0.1.20']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function a_visitor_supplied_forwarded_for_is_never_believed(): void
    {
        $this->fromLoadBalancer([UseCloudFrontViewerAddress::HEADER => '203.0.113.9:1', 'X-Forwarded-For' => '1.2.3.4, 203.0.113.9'])
            ->assertJson(['ip' => '203.0.113.9']);
        $this->fromLoadBalancer(['X-Forwarded-For' => '1.2.3.4'])->assertJson(['ip' => '10.0.1.20']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function the_unverified_health_check_picks_no_address_by_any_header(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get('/up', [self::VIEWER_IP_HEADER => '198.51.100.99', UseCloudFrontViewerAddress::HEADER => '198.51.100.98:1', 'X-Forwarded-For' => '198.51.100.97'])
            ->assertJson(['ip' => '10.0.1.20']);
    }

    #[Test]
    public function without_an_edge_either_header_is_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get('/whoami', [self::VIEWER_IP_HEADER => '198.51.100.99', UseCloudFrontViewerAddress::HEADER => '198.51.100.98:1'])
            ->assertJson(['ip' => '10.0.1.20']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function a_request_that_did_not_pass_the_edge_check_is_given_no_address_by_the_middleware(): void
    {
        $request = Request::create('/whoami', 'GET', server: ['REMOTE_ADDR' => '10.0.1.20']);
        $request->headers->add([self::VIEWER_IP_HEADER => '198.51.100.99', UseCloudFrontViewerAddress::HEADER => '198.51.100.98:1', 'X-Forwarded-For' => '198.51.100.97']);

        $this->app->make(UseCloudFrontViewerAddress::class)->handle($request, fn (Request $served) => response((string) $served->headers->get('X-Forwarded-For', 'none')));

        $this->assertNull($request->headers->get('X-Forwarded-For'));
        $this->assertFalse(VerifyEdgeOrigin::passed($request));
    }

    /** @param array<string, string> $headers */
    private function fromLoadBalancer(array $headers): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get('/whoami', [VerifyEdgeOrigin::HEADER => self::SECRET, ...$headers]);
    }

    protected function setEdgeSecret($app): void
    {
        $app['config']->set('moonrise.edge.secret', self::SECRET);
    }
}
