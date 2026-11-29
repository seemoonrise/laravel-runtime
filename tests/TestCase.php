<?php

// Base test case: boots a minimal Laravel app (Orchestra Testbench) with the Moonrise service provider loaded.

namespace Moonrise\Runtime\Tests;

use Moonrise\Runtime\MoonriseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class];
    }
}
