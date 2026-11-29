<?php

// Test provider: an app with an admin guard of its own that is a stateful guard but no SessionGuard.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Support\ServiceProvider;

final class AdminGuardProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['config']->set('auth.guards.admin', ['driver' => 'admin', 'provider' => 'users']);
        $this->app['auth']->extend('admin', fn (): AdminGuard => new AdminGuard);
    }
}
