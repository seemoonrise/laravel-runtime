<?php

// Test provider: an app that replaces all three keyring pieces with its own, registered after Moonrise's as an
// app's providers are: its own session guard, its own AuthenticateSession and its own closure signing key.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Auth\SessionGuard;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\ServiceProvider;
use Laravel\SerializableClosure\SerializableClosure;

final class AppOwnKeyringProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuthenticateSession::class, AppAuthenticateSession::class);
        SerializableClosure::setSecretKey('the-apps-own-closure-key');
    }

    public function boot(): void
    {
        $this->app['auth']->extend('session', fn ($app, string $name, array $config): SessionGuard => new AppSessionGuard(
            $name,
            $app['auth']->createUserProvider($config['provider'] ?? null),
            $app['session.store'],
        ));
    }
}
