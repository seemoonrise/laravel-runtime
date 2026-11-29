<?php

// M4-D7's host rules: the environment's primary domain (MOONRISE_PRIMARY_DOMAIN, chosen explicitly, never derived) and every domain it answers on (MOONRISE_DOMAINS: its own domains and its CloudFront domain, comma-separated; the primary always among them). A request is served as its viewer host only when the edge verified it and that host, as one bare DNS name (the default https port allowed), is in the list; anything else is served as the primary domain.

namespace Moonrise\Runtime\Http;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;

final readonly class ViewerHosts
{
    /** Dot-separated labels of letters, digits and inner hyphens, each 1 to 63 characters: no port, path, userinfo or trailing dot. */
    private const string DNS_NAME = '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    private const string DEFAULT_PORT = ':443';

    /** @param list<string> $domains */
    private function __construct(
        public string $primary,
        public array $domains,
    ) {}

    /**
     * Null without a usable primary domain: then nothing here applies (local development, or an M2 or M3
     * environment compiled before the domain list existed).
     */
    public static function fromConfig(Config $config): ?self
    {
        $primary = self::hostOf($config->get('moonrise.edge.primary_domain'));

        if ($primary === null) {
            return null;
        }

        return new self($primary, array_values(array_unique([$primary, ...self::listed($config->get('moonrise.edge.domains'))])));
    }

    /**
     * The host to serve $request as: its viewer host when the edge verified the request and the host is listed,
     * otherwise the primary domain. A header given more than once is never believed.
     */
    public function for(Request $request, bool $edgeVerified): string
    {
        if (! $edgeVerified) {
            return $this->primary;
        }

        $values = $request->headers->all(strtolower(UseViewerHost::HEADER));
        $host = count($values) === 1 ? self::hostOf($values[0]) : null;

        return $host !== null && in_array($host, $this->domains, true) ? $host : $this->primary;
    }

    /** @return list<string> */
    private static function listed(mixed $domains): array
    {
        $entries = is_array($domains) ? $domains : explode(',', is_string($domains) ? $domains : '');

        return array_values(array_filter(array_map(self::hostOf(...), $entries)));
    }

    /** The value as one lower-case DNS name, its default https port dropped; null for anything else. */
    private static function hostOf(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $host = strtolower(trim($value));

        if (str_ends_with($host, self::DEFAULT_PORT)) {
            $host = substr($host, 0, -strlen(self::DEFAULT_PORT));
        }

        return preg_match(self::DNS_NAME, $host) === 1 ? $host : null;
    }
}
