<?php

// Test provider: an app that registers its own s3 builder while booting and builds (and keeps) the s3 disk with it
// right away, so the disk exists before Moonrise wraps the app's builder once the app has booted.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;

final class HoldsADiskBuiltWhileBooting extends ServiceProvider
{
    public static ?Filesystem $held = null;

    public function boot(): void
    {
        $this->app['filesystem']->extend('s3', fn ($app, array $config) => $app['filesystem']->createS3Driver($config));
        self::$held = $this->app['filesystem']->disk('s3');
    }
}
