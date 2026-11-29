<?php

// Test provider that boots before Moonrise's, as another package's can, and resolves the s3 disk, so Laravel has
// already built and cached it when Moonrise's own disk builder is registered.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Support\ServiceProvider;

final class ResolvesTheS3DiskEarly extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['filesystem']->disk('s3');
    }
}
