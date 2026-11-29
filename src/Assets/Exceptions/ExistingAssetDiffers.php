<?php

// Thrown when a key moonrise:assets:publish would write already holds a different file (M6-D13). The key is never
// overwritten, so the release would serve the old file under the new build's name; the run fails instead. Vite's
// content-hashed names never collide, so this means a build without hashes, or a tampered bucket.

namespace Moonrise\Runtime\Assets\Exceptions;

use RuntimeException;

final class ExistingAssetDiffers extends RuntimeException
{
    public const string CODE = 'ExistingObjectDiffers';

    public static function at(string $key): self
    {
        return new self("Moonrise: {$key} already holds a different file, and published keys are never overwritten. Build with content-hashed names.");
    }
}
