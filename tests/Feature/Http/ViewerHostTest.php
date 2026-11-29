<?php

// Feature tests for M4-D7's viewer host. Behind the edge a request arrives on API Gateway's or the load balancer's host, but is served as the domain the visitor used: X-Moonrise-Viewer-Host (set by the edge's viewer-request function), believed only on an edge-verified request and only when it is one of MOONRISE_DOMAINS. Anything else is served as MOONRISE_PRIMARY_DOMAIN, always https on 443, and forwarded-host, -proto and -port headers are never believed. So host-signed webhooks (Twilio), signed URLs and redirects work on every domain; console code uses APP_URL. An old MOONRISE_PUBLIC_URL left alongside no longer forces the root.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Moonrise\Runtime\Http\UseViewerHost;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Tests\Support\Http\GeneratesUrlEarly;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ViewerHostTest extends TestCase
{
    private const string SECRET = 'edge-secret-for-tests';

    private const string TWILIO_TOKEN = 'twilio-auth-token-for-tests';

    private const string ORIGIN = 'https://abc123.execute-api.us-east-2.amazonaws.com';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://a.example.com');
        $app['config']->set('moonrise.release', '7');
        $app['config']->set('moonrise.edge.secret', self::SECRET);
        $app['config']->set('moonrise.edge.domains', 'a.example.com,b.example.com,d111.cloudfront.net');
        $app['config']->set('moonrise.edge.primary_domain', 'a.example.com');
        $app['config']->set('moonrise.edge.public_url', 'https://d111.cloudfront.net');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/whereami', fn () => ['url' => url('/x')]);
        Route::get('/go', fn () => redirect('/dashboard'));
        Route::get('/make-signed', fn () => URL::temporarySignedRoute('signed', now()->addMinutes(5)));
        Route::get('/signed', fn () => 'signature accepted')->name('signed')->middleware('signed');
        Route::post('/twilio/sms', fn (Request $request) => hash_equals(self::twilioSignature($request->fullUrl(), $request->post()), (string) $request->header('X-Twilio-Signature'))
            ? response('valid')
            : response('invalid', 403));
    }

    /** @return array<string, array{string}> */
    public static function domains(): array
    {
        return ['the first domain' => ['a.example.com'], 'the second domain' => ['b.example.com']];
    }

    #[Test]
    #[DataProvider('domains')]
    public function a_twilio_signature_over_the_url_twilio_called_validates_on_each_domain(string $domain): void
    {
        $fields = ['To' => '+15550002222', 'From' => '+15550001111', 'Body' => 'Hello there, ünïcode & more'];
        $query = '?AccountSid=AC123&MessageSid=SM%2B1';
        $signature = self::twilioSignature("https://{$domain}/twilio/sms{$query}", $fields);

        $this->post(self::ORIGIN."/twilio/sms{$query}", $fields, $this->fromTheEdge($domain, ['X-Twilio-Signature' => $signature]))
            ->assertOk();
    }

    #[Test]
    public function a_twilio_signature_made_for_one_domain_fails_on_another(): void
    {
        $fields = ['Body' => 'hi'];
        $signature = self::twilioSignature('https://b.example.com/twilio/sms', $fields);

        $this->post(self::ORIGIN.'/twilio/sms', $fields, $this->fromTheEdge('a.example.com', ['X-Twilio-Signature' => $signature]))
            ->assertForbidden();
    }

    #[Test]
    public function a_signed_url_made_on_one_domain_validates_there_and_fails_on_another(): void
    {
        $link = (string) $this->get(self::ORIGIN.'/make-signed', $this->fromTheEdge('b.example.com'))->getContent();
        $this->assertStringStartsWith('https://b.example.com/signed?', $link);
        $pathAndQuery = substr($link, strlen('https://b.example.com'));

        $this->get(self::ORIGIN.$pathAndQuery, $this->fromTheEdge('b.example.com'))->assertOk()->assertSee('signature accepted');
        $this->get(self::ORIGIN.$pathAndQuery, $this->fromTheEdge('a.example.com'))->assertForbidden();
    }

    #[Test]
    public function a_redirect_keeps_the_visitors_domain(): void
    {
        $this->get(self::ORIGIN.'/go', $this->fromTheEdge('b.example.com'))->assertRedirect('https://b.example.com/dashboard');
    }

    #[Test]
    public function consecutive_requests_on_different_domains_share_no_generated_urls(): void
    {
        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge('b.example.com'))->assertJson(['url' => 'https://b.example.com/x']);
        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge('d111.cloudfront.net'))->assertJson(['url' => 'https://d111.cloudfront.net/x']);
        $this->get(self::ORIGIN.'/whereami', [VerifyEdgeOrigin::HEADER => self::SECRET])->assertJson(['url' => 'https://a.example.com/x']);
    }

    #[Test]
    public function a_url_generated_before_the_host_is_chosen_does_not_pin_the_root(): void
    {
        $this->app->make(Kernel::class)->prependMiddleware(GeneratesUrlEarly::class);

        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge('b.example.com'))->assertJson(['url' => 'https://b.example.com/x']);
    }

    /** @return array<string, array{string}> */
    public static function spoofedHosts(): array
    {
        return [
            'a host outside the list' => ['evil.example'],
            'a non-default port' => ['b.example.com:8443'],
            'a path' => ['b.example.com/evil'],
            'userinfo' => ['evil.example@b.example.com'],
            'a scheme' => ['https://b.example.com'],
            'two values' => ['b.example.com, d111.cloudfront.net'],
            'a trailing dot' => ['b.example.com.'],
            'an empty label' => ['b..example.com'],
            'nothing' => [''],
        ];
    }

    #[Test]
    #[DataProvider('spoofedHosts')]
    public function a_host_that_is_not_one_of_the_domains_falls_back_to_the_primary_domain(string $host): void
    {
        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge($host))->assertJson(['url' => 'https://a.example.com/x']);
    }

    #[Test]
    public function the_host_is_compared_without_case_and_with_the_default_port_dropped(): void
    {
        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge('B.Example.COM'))->assertJson(['url' => 'https://b.example.com/x']);
        $this->get(self::ORIGIN.'/whereami', $this->fromTheEdge('b.example.com:443'))->assertJson(['url' => 'https://b.example.com/x']);
    }

    #[Test]
    public function forwarded_host_proto_and_port_headers_are_never_believed(): void
    {
        $forwarded = ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http', 'X-Forwarded-Port' => '8080'];

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get(self::ORIGIN.'/whereami', $this->fromTheEdge('b.example.com', $forwarded))
            ->assertJson(['url' => 'https://b.example.com/x']);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.20'])
            ->get(self::ORIGIN.'/whereami', [VerifyEdgeOrigin::HEADER => self::SECRET, ...$forwarded])
            ->assertJson(['url' => 'https://a.example.com/x']);
    }

    #[Test]
    public function without_an_edge_check_the_viewer_header_is_never_believed(): void
    {
        config()->set('moonrise.edge.secret', null);
        config()->set('moonrise.release', null);

        $this->get(self::ORIGIN.'/whereami', [UseViewerHost::HEADER => 'b.example.com'])->assertJson(['url' => 'https://a.example.com/x']);
    }

    #[Test]
    public function a_request_the_edge_check_did_not_pass_is_served_as_the_primary_domain(): void
    {
        $request = Request::create(self::ORIGIN.'/whereami', server: ['HTTP_X_MOONRISE_VIEWER_HOST' => 'b.example.com']);

        $this->assertSame('https://a.example.com', $this->hostServedFor($request));
    }

    #[Test]
    public function a_viewer_header_given_twice_falls_back_to_the_primary_domain(): void
    {
        $request = Request::create(self::ORIGIN.'/whereami');
        $request->attributes->set(VerifyEdgeOrigin::AUTHENTICATED, true);
        $request->headers->set(UseViewerHost::HEADER, ['b.example.com', 'b.example.com']);

        $this->assertSame('https://a.example.com', $this->hostServedFor($request));
    }

    #[Test]
    public function console_urls_use_app_url_and_never_the_old_public_url(): void
    {
        (new SetRequestForConsole)->bootstrap($this->app);
        Artisan::command('moonrise-test:url', function (): void {
            $this->line(url('/x'));
        });

        $this->artisan('moonrise-test:url')->expectsOutput('https://a.example.com/x')->assertExitCode(0);
    }

    /** The scheme and host the request is served as, once UseViewerHost has run. */
    private function hostServedFor(Request $request): string
    {
        return (string) $this->app->make(UseViewerHost::class)
            ->handle($request, fn (Request $served) => response($served->getSchemeAndHttpHost()))
            ->getContent();
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function fromTheEdge(string $viewerHost, array $headers = []): array
    {
        return [VerifyEdgeOrigin::HEADER => self::SECRET, UseViewerHost::HEADER => $viewerHost, ...$headers];
    }

    /**
     * Twilio's request signature: an HMAC-SHA1, keyed by the auth token, over the exact URL it called followed by
     * every POST field's name and value, sorted by name.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function twilioSignature(string $url, array $fields): string
    {
        ksort($fields);
        $data = $url;

        foreach ($fields as $name => $value) {
            $data .= $name.$value;
        }

        return base64_encode(hash_hmac('sha1', $data, self::TWILIO_TOKEN, true));
    }
}
