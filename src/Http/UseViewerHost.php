<?php

// Middleware (M4-D7, step 4): behind the edge a request arrives with API Gateway's or the load balancer's host, so before routing it is given the host the visitor used (ViewerHosts: the edge's X-Moonrise-Viewer-Host, believed only on an edge-verified request for a listed domain, else the primary domain), https on 443. Laravel then checks signed URLs and builds redirects and URLs for that domain; the URL generator is pointed at the rewritten request, so a URL made before this ran never pins the root. Forwarded-host, -proto and -port headers are never believed. Without a primary domain, an older environment's MOONRISE_PUBLIC_URL still rewrites every request to that one URL (PublicUrl); with neither, nothing changes.

namespace Moonrise\Runtime\Http;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Symfony\Component\HttpFoundation\Response;

final readonly class UseViewerHost
{
    /** Set by the edge's viewer-request function on every behaviour, overwriting whatever the visitor sent. */
    public const string HEADER = 'X-Moonrise-Viewer-Host';

    private const int HTTPS_PORT = 443;

    public function __construct(
        private Config $config,
        private UrlGenerator $url,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $hosts = ViewerHosts::fromConfig($this->config);

        if ($hosts !== null) {
            $this->serveAs($request, $hosts->for($request, VerifyEdgeOrigin::passed($request)));

            return $next($request);
        }

        PublicUrl::fromConfig($this->config)?->applyTo($request);

        return $next($request);
    }

    private function serveAs(Request $request, string $host): void
    {
        $request->headers->set('Host', $host);
        $request->server->set('HTTP_HOST', $host);
        $request->server->set('HTTPS', 'on');
        $request->server->set('SERVER_PORT', self::HTTPS_PORT);

        $this->url->setRequest($request);
    }
}
