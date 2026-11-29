<?php

// Middleware: behind Moonrise's edge, the client IP is the one CloudFront saw. CloudFront APPENDS to whatever
// X-Forwarded-For the visitor sent, so that chain can't be trusted. CloudFront-Viewer-Address ("ip:port") is set by
// CloudFront itself, so it replaces X-Forwarded-For before the trusted-proxy check reads it. Without it the header
// is dropped, and the IP falls back to the load balancer's or API Gateway's address. Only an edge-verified request's
// CloudFront-Viewer-Address is believed: the health check is called directly, so there the header is whatever the
// caller sent (M4-D7: its exemption grants no header trust).
// Requires the origin request policy to forward CloudFront-Viewer-Address.

namespace Moonrise\Runtime\Http;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class UseCloudFrontViewerAddress
{
    public const string HEADER = 'CloudFront-Viewer-Address';

    public function __construct(private Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isBehindTheEdge()) {
            return $next($request);
        }

        $request->headers->remove('X-Forwarded-For');

        $viewerIp = VerifyEdgeOrigin::passed($request) ? $this->viewerIp($request) : null;

        if ($viewerIp !== null) {
            $request->headers->set('X-Forwarded-For', $viewerIp);
        }

        return $next($request);
    }

    private function isBehindTheEdge(): bool
    {
        return EdgeSecrets::fromConfig($this->config)->isConfigured();
    }

    /** "203.0.113.9:46532" or "2001:db8::7:443": the port is whatever follows the last colon. */
    private function viewerIp(Request $request): ?string
    {
        $address = (string) $request->header(self::HEADER);
        $separator = strrpos($address, ':');

        if ($separator === false) {
            return null;
        }

        $ip = substr($address, 0, $separator);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }
}
