<?php

// Feature tests for apps behind Moonrise's edge, in the shape M0, M2 and M3 compile (MOONRISE_PUBLIC_URL and MOONRISE_EDGE_SECRET, no domain list), which must keep working until M4's compiler writes the domains (ViewerHostTest). CloudFront fronts both runtimes, but the app sees the load
// balancer's or API Gateway's host, so generated URLs must use the public URL. The client IP comes from CloudFront's
// own CloudFront-Viewer-Address header: CloudFront APPENDS to a visitor-supplied X-Forwarded-For, so trusting that
// chain would let anyone choose their IP.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Moonrise\Runtime\Http\UsePublicUrlForIncomingRequests;
use Moonrise\Runtime\Http\UseViewerHost;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

final class BehindTheEdgeTest extends TestCase
{
    private const string SECRET = 'secret-from-moonrise';

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        Route::get('/whoami', fn (Request $request) => ['link' => url('/dashboard'), 'ip' => $request->ip()]);
        Route::get('/signed', fn () => 'signature accepted')->name('signed')->middleware('signed');
    }

    #[Test]
    #[DefineEnvironment('setPublicUrl')]
    public function generated_urls_use_the_public_url_not_the_internal_host(): void
    {
        $this->get('http://ip-10-0-1-5.us-east-2.compute.internal/whoami')
            ->assertJson(['link' => 'https://m0.moonrise.test/dashboard']);
    }

    #[Test]
    #[DefineEnvironment('setPublicUrl')]
    public function a_signed_link_made_for_the_public_url_is_accepted_on_the_internal_host(): void
    {
        $link = URL::temporarySignedRoute('signed', now()->addMinutes(5));
        $this->assertStringStartsWith('https://m0.moonrise.test/signed?', $link);

        $internal = 'http://ip-10-0-1-5.us-east-2.compute.internal'.substr($link, strlen('https://m0.moonrise.test'));

        $this->get($internal)->assertOk()->assertSee('signature accepted');
    }

    #[Test]
    #[DefineEnvironment('setPublicUrlAndEdgeSecret')]
    public function an_m2_shaped_environment_ignores_the_viewer_header(): void
    {
        $this->get('http://ip-10-0-1-5.us-east-2.compute.internal/whoami', [VerifyEdgeOrigin::HEADER => self::SECRET, UseViewerHost::HEADER => 'evil.example'])
            ->assertJson(['link' => 'https://m0.moonrise.test/dashboard']);
    }

    #[Test]
    #[DefineEnvironment('setPublicUrl')]
    public function the_deprecated_public_url_middleware_still_rewrites_to_the_public_url(): void
    {
        $request = Request::create('http://ip-10-0-1-5.us-east-2.compute.internal/whoami');

        $served = $this->app->make(UsePublicUrlForIncomingRequests::class)
            ->handle($request, fn (Request $served) => response($served->getSchemeAndHttpHost()));

        $this->assertSame('https://m0.moonrise.test', $served->getContent());
    }

    #[Test]
    public function without_a_public_url_generated_urls_follow_the_request(): void
    {
        $this->get('http://localhost/whoami')->assertJson(['link' => 'http://localhost/dashboard']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function behind_the_edge_the_client_ip_is_the_viewer_address_cloudfront_saw(): void
    {
        $this->fromLoadBalancer(['CloudFront-Viewer-Address' => '203.0.113.9:46532', 'X-Forwarded-For' => '1.2.3.4, 203.0.113.9'])
            ->assertJson(['ip' => '203.0.113.9']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function a_visitor_supplied_forwarded_for_is_never_believed(): void
    {
        $this->fromLoadBalancer(['X-Forwarded-For' => '1.2.3.4'])->assertJson(['ip' => '10.0.1.20']);
    }

    #[Test]
    #[DefineEnvironment('setEdgeSecret')]
    public function an_ipv6_viewer_address_loses_only_its_port(): void
    {
        $this->fromLoadBalancer(['CloudFront-Viewer-Address' => '2001:db8::7:443'])->assertJson(['ip' => '2001:db8::7']);
    }

    #[Test]
    public function outside_the_edge_forwarded_headers_are_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get('/whoami', ['X-Forwarded-For' => '203.0.113.9'])
            ->assertJson(['ip' => '10.0.1.20']);
    }

    /** @param array<string, string> $headers */
    private function fromLoadBalancer(array $headers): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get('/whoami', [VerifyEdgeOrigin::HEADER => self::SECRET, ...$headers]);
    }

    protected function setPublicUrl($app): void
    {
        $app['config']->set('moonrise.edge.public_url', 'https://m0.moonrise.test');
    }

    protected function setEdgeSecret($app): void
    {
        $app['config']->set('moonrise.edge.secret', self::SECRET);
    }

    protected function setPublicUrlAndEdgeSecret($app): void
    {
        $this->setPublicUrl($app);
        $this->setEdgeSecret($app);
        $app['config']->set('moonrise.release', '3');
    }
}
