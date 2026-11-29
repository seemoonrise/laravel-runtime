<?php

// Middleware (M4-D7, steps 1 and 2): only serve requests that came through Moonrise's CloudFront edge. CloudFront adds a secret header; anything calling the load balancer or API Gateway directly is refused with 403. Either accepted slot opens it (EdgeSecrets: M4-D10's two slots, so a rotation never refuses a request). A request that passes is marked edge-verified, and only such a request's viewer host is ever believed. The presented secret is taken off the request first, so the app, its logs and its error reports never hold it. An app deployed behind the edge (MOONRISE_RELEASE and an edge address) without a usable secret refuses with 503 rather than serving unverified; otherwise, without a secret, the check is off (local development, an app's own tests). The health check is exempt, and its exemption grants no trust: it is never marked.

namespace Moonrise\Runtime\Http;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class VerifyEdgeOrigin
{
    public const string HEADER = 'X-Moonrise-Edge';

    /** The request attribute an edge-verified request carries; set only here, never from anything the request sent. */
    public const string AUTHENTICATED = 'moonrise.edge_verified';

    private const string SERVER_KEY = 'HTTP_X_MOONRISE_EDGE';

    public function __construct(private Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (self::passed($request)) {
            return $next($request);
        }

        $presented = self::takeSecret($request);

        if (self::isHealthCheck($this->config, $request)) {
            return $next($request);
        }

        $secrets = EdgeSecrets::fromConfig($this->config);

        if (! $secrets->isConfigured()) {
            return $this->withoutASecret($request, $next);
        }

        if (! $secrets->accepts($presented)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $request->attributes->set(self::AUTHENTICATED, true);

        return $next($request);
    }

    /** Whether this request passed the edge check. */
    public static function passed(Request $request): bool
    {
        return $request->attributes->get(self::AUTHENTICATED) === true;
    }

    /** The health-check paths the load balancer and the operator call directly (moonrise.edge.exempt). */
    public static function isHealthCheck(Config $config, Request $request): bool
    {
        $paths = $config->get('moonrise.edge.exempt', []);

        return is_array($paths) && $paths !== [] && $request->is(...$paths);
    }

    private function withoutASecret(Request $request, Closure $next): Response
    {
        if ($this->isDeployedBehindTheEdge()) {
            abort(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $next($request);
    }

    /**
     * A release and an edge address: every HTTP workload Moonrise has compiled since M0 has both (a primary domain,
     * or an older environment's public URL), and they are plain values that stay put when a secret goes missing.
     * A release alone is only an app's own tests.
     */
    private function isDeployedBehindTheEdge(): bool
    {
        return DeployedRelease::fromConfig($this->config) !== null
            && (ViewerHosts::fromConfig($this->config) !== null || PublicUrl::fromConfig($this->config) !== null);
    }

    /** The presented secret, removed from the request and the process's server variables. */
    private static function takeSecret(Request $request): string
    {
        $presented = $request->headers->get(self::HEADER);

        $request->headers->remove(self::HEADER);
        $request->server->remove(self::SERVER_KEY);
        unset($_SERVER[self::SERVER_KEY]);

        return is_string($presented) ? $presented : '';
    }
}
