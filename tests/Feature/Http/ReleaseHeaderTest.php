<?php

// Feature tests for the health check under M4: /up answers without the edge secret (the load balancer and the operator's warm-up invocation call it directly, M4-D2), carries X-Moonrise-Release with this process's release number, and its exemption never grants header trust: it is always served as the primary domain and never takes the client IP from CloudFront-Viewer-Address.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Moonrise\Runtime\Http\AddReleaseHeader;
use Moonrise\Runtime\Http\UseViewerHost;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ReleaseHeaderTest extends TestCase
{
    private const string SECRET = 'edge-secret-for-tests';

    private const string ORIGIN = 'https://abc123.execute-api.us-east-2.amazonaws.com';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.release', '42');
        $app['config']->set('moonrise.edge.secret', self::SECRET);
        $app['config']->set('moonrise.edge.domains', 'a.example.com,b.example.com');
        $app['config']->set('moonrise.edge.primary_domain', 'a.example.com');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/up', fn (Request $request) => ['url' => url('/x'), 'ip' => $request->ip()]);
        Route::get('/dashboard', fn () => 'ok');
    }

    #[Test]
    public function the_health_check_answers_without_the_secret_and_names_the_release(): void
    {
        $this->get(self::ORIGIN.'/up')->assertOk()->assertHeader(AddReleaseHeader::HEADER, '42');
    }

    #[Test]
    public function only_the_health_check_names_the_release(): void
    {
        $this->get(self::ORIGIN.'/dashboard', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertOk()->assertHeaderMissing(AddReleaseHeader::HEADER);
    }

    #[Test]
    public function without_a_release_there_is_no_release_header(): void
    {
        config()->set('moonrise.release', null);

        $this->get(self::ORIGIN.'/up')->assertOk()->assertHeaderMissing(AddReleaseHeader::HEADER);
    }

    #[Test]
    public function a_deployed_app_without_its_secret_still_answers_the_health_check(): void
    {
        config()->set('moonrise.edge.secret', null);

        $this->get(self::ORIGIN.'/up')->assertOk()->assertHeader(AddReleaseHeader::HEADER, '42');
    }

    #[Test]
    public function the_health_check_never_applies_the_viewer_header_even_with_the_secret(): void
    {
        $this->get(self::ORIGIN.'/up', [UseViewerHost::HEADER => 'b.example.com'])->assertJson(['url' => 'https://a.example.com/x']);
        $this->get(self::ORIGIN.'/up', [VerifyEdgeOrigin::HEADER => self::SECRET, UseViewerHost::HEADER => 'b.example.com'])
            ->assertJson(['url' => 'https://a.example.com/x']);
    }

    #[Test]
    public function the_health_check_never_takes_the_client_ip_from_a_header(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get(self::ORIGIN.'/up', ['CloudFront-Viewer-Address' => '203.0.113.9:46532', 'X-Forwarded-For' => '203.0.113.9'])
            ->assertJson(['ip' => '10.0.1.20']);
    }
}
