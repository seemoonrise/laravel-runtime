<?php

// The one public URL an M0, M2 or M3 environment is reached at (MOONRISE_PUBLIC_URL, the CloudFront domain), from before M4's domain list: every request is rewritten to its scheme, host and port, exactly as UsePublicUrlForIncomingRequests always did. Kept until M4's compiler writes MOONRISE_PRIMARY_DOMAIN, which takes precedence.

namespace Moonrise\Runtime\Http;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;

final readonly class PublicUrl
{
    private function __construct(
        private string $scheme,
        private string $host,
        private ?int $port,
    ) {}

    public static function fromConfig(Config $config): ?self
    {
        $url = $config->get('moonrise.edge.public_url');

        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return new self($parts['scheme'], $parts['host'], $parts['port'] ?? null);
    }

    public function applyTo(Request $request): void
    {
        $isHttps = $this->scheme === 'https';
        $port = $this->port ?? ($isHttps ? 443 : 80);

        $request->headers->set('Host', $this->port !== null ? "{$this->host}:{$port}" : $this->host);
        $request->server->set('HTTPS', $isHttps ? 'on' : 'off');
        $request->server->set('SERVER_PORT', $port);
    }
}
