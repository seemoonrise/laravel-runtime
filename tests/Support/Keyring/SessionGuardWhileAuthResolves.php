<?php

// Test provider: an app that registers its own session guard from a `resolving('auth')` callback, which Laravel runs
// before any `afterResolving` one.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\ServiceProvider;

final class SessionGuardWhileAuthResolves extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving('auth', function (AuthManager $auth): void {
            $auth->extend('session', fn ($app, string $name, array $config): SessionGuard => new AppSessionGuard($name, $app['auth']->createUserProvider($config['provider'] ?? null), $app['session.store']));
        });
    }
}
