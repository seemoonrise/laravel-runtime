<?php

// Test provider registered before Moonrise's that resolves the default disk while registering, as an early package
// can: Laravel keeps that disk (filesystem.disk) as a singleton, and the provider keeps its own reference to it.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;

final class HoldsTheDefaultDiskEarly extends ServiceProvider
{
    public static ?Filesystem $held = null;

    public function register(): void
    {
        self::$held = $this->app['filesystem.disk'];
    }
}
