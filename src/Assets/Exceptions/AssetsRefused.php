<?php

// Thrown when moonrise:assets:publish refuses its whole run before any upload (M6-D13): no assets bucket, no Vite
// manifest or one it cannot read, a listed path that could leak something other than built assets, or anything in
// public/build (listed or not) that a build never makes: a symlink, a dotfile or a PHP file.

namespace Moonrise\Runtime\Assets\Exceptions;

use RuntimeException;

final class AssetsRefused extends RuntimeException
{
    public static function noBucket(): self
    {
        return new self('Moonrise: MOONRISE_ASSETS_BUCKET is not set, so there is nowhere to publish the build to.');
    }

    public static function noManifest(): self
    {
        return new self('Moonrise: there is no Vite manifest at public/build/manifest.json; build the assets (npm run build) into the image.');
    }

    public static function symlinkedBuild(): self
    {
        return new self('Moonrise: public or public/build is a symlink; publish only a build that lives in the image itself.');
    }

    public static function unreadableManifest(string $why): self
    {
        return new self("Moonrise: public/build/manifest.json is not a Vite manifest ({$why}).");
    }

    public static function inBuild(string $path, string $why): self
    {
        return new self('Moonrise: public/build holds ['.$path."], which is {$why}; a Vite build never makes one, so nothing was published.");
    }

    public static function path(string $path, string $why): self
    {
        return new self('Moonrise: the manifest lists ['.$path."], which is {$why}; nothing was published.");
    }
}
