<?php

// First provider of a WorkerApp: applies settings.json's config in register(), before Moonrise's and Horizon's
// providers merge their defaults under it. (Testbench loads configuration by calling LoadConfiguration directly, so
// no "bootstrapped" event fires that a hook could use.)

namespace Moonrise\Runtime\Tests\Support\WorkerApp;

use Illuminate\Support\ServiceProvider;

final class HarnessConfigServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $settings = json_decode((string) file_get_contents($this->app->basePath('settings.json')), true);

        foreach ($settings['config'] as $key => $value) {
            $this->app['config']->set($key, $value);
        }
    }
}
