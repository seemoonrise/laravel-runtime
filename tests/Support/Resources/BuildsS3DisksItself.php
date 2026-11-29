<?php

// Test provider that registers its own s3 disk builder while it boots, as an app's AppServiceProvider can,
// counting the disks it builds. FilesystemManager binds a builder to itself, so the class is named in full.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Support\ServiceProvider;

final class BuildsS3DisksItself extends ServiceProvider
{
    public static int $built = 0;

    public function boot(): void
    {
        $this->app['filesystem']->extend('s3', function ($app, array $config) {
            BuildsS3DisksItself::$built++;

            return $app['filesystem']->createS3Driver($config);
        });
    }
}
