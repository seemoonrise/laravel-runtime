<?php

// Middleware: the health check (`/up`, the paths the load balancer calls directly) answers with X-Moonrise-Release, this process's release number, so the operator's warm-up invocation and a domain's activation check can tell which release answered (M4-D2). No other response carries it, and outside a deployment there is none.

namespace Moonrise\Runtime\Http;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AddReleaseHeader
{
    public const string HEADER = 'X-Moonrise-Release';

    public function __construct(private Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $release = DeployedRelease::fromConfig($this->config);

        if ($release !== null && VerifyEdgeOrigin::isHealthCheck($this->config, $request)) {
            $response->headers->set(self::HEADER, $release);
        }

        return $response;
    }
}
