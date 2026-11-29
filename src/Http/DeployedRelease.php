<?php

// The release this process belongs to (MOONRISE_RELEASE, stamped on every task and function by the deploy), or null outside a Moonrise deployment. With an edge address beside it, it is what makes an app deployed behind the edge: such an app never serves a request it could not verify came through the edge.

namespace Moonrise\Runtime\Http;

use Illuminate\Contracts\Config\Repository as Config;

final readonly class DeployedRelease
{
    public static function fromConfig(Config $config): ?string
    {
        $release = $config->get('moonrise.release');

        if (! is_string($release) && ! is_int($release)) {
            return null;
        }

        $release = trim((string) $release);

        return $release === '' ? null : $release;
    }
}
