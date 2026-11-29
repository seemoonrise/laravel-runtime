<?php

// Laravel's session guard while an APP_KEY rotation is under way (M6-D10). Laravel keys the remember-me cookie's
// password hash (and auth.session's) to APP_KEY alone, so a switch would log everyone out; this guard also accepts a
// hash under any previous key and re-issues the cookie under the encrypting one. It keeps Laravel's own session key
// and cookie name (Laravel derives both from the guard's class), so the release that binds it logs nobody out. It is
// created exactly as AuthManager::createSessionDriver creates Laravel's (identical on 12.47 and 13), and registered
// only with APP_PREVIOUS_KEYS set; an app's own Auth::extend('session'), before or after, wins.

namespace Moonrise\Runtime\Keyring;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;

final class KeyringSessionGuard extends SessionGuard
{
    /** @var list<string> */
    private array $previousHashKeys = [];

    /**
     * Leaves a session creator the app already registered (from a resolving('auth') callback, which Laravel runs
     * before this one) in charge. AuthManager binds a creator to itself, so the class is named in full inside it.
     */
    public static function extend(AuthManager $auth): void
    {
        if ((fn (): bool => isset($this->customCreators['session']))->call($auth)) {
            return;
        }

        $auth->extend('session', fn (Application $app, string $name, array $config): KeyringSessionGuard => KeyringSessionGuard::create($auth, $app, $name, $config));
    }

    /** @param array<string, mixed> $config */
    public static function create(AuthManager $auth, Application $app, string $name, array $config): self
    {
        $guard = new self(
            $name,
            $auth->createUserProvider($config['provider'] ?? null),
            $app['session.store'],
            rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
            timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
            hashKey: $app['config']->get('app.key'),
        );

        $guard->previousHashKeys = AcceptedKeys::fromConfig($app['config'])->previous;
        $guard->setCookieJar($app['cookie']);
        $guard->setDispatcher($app['events']);
        $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

        if (isset($config['remember'])) {
            $guard->setRememberDuration($config['remember']);
        }

        return $guard;
    }

    public function getName()
    {
        return 'login_'.$this->name.'_'.sha1(SessionGuard::class);
    }

    public function getRecallerName()
    {
        return 'remember_'.$this->name.'_'.sha1(SessionGuard::class);
    }

    /** Whether $stored is the hash Laravel's guard would have made of $passwordHash under one of the previous keys. */
    public function matchesAPreviousKey(string $passwordHash, string $stored): bool
    {
        foreach ($this->previousHashKeys as $key) {
            if (hash_equals($this->hashPasswordForCookieUnder($key, $passwordHash), $stored)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Laravel 13 (and 12 since its recaller fix) checks the cookie's hash against APP_KEY only; Laravel 12.47 does not
     * check it here at all (auth.session does). Either way a cookie whose hash is under a previous key is re-issued.
     *
     * @param  Recaller  $recaller
     */
    protected function userFromRecaller($recaller)
    {
        $user = parent::userFromRecaller($recaller);

        if ($user !== null) {
            $this->reissueWhenHashedUnderAPreviousKey($user, $recaller);

            return $user;
        }

        return $this->viaRemember ? $this->userRememberedUnderAPreviousKey($recaller) : null;
    }

    /** Laravel matched the cookie's token but not its hash: the hash may be under a previous key. */
    private function userRememberedUnderAPreviousKey(Recaller $recaller): ?Authenticatable
    {
        $user = $this->provider->retrieveByToken($recaller->id(), $recaller->token());

        return $user !== null && $this->reissueWhenHashedUnderAPreviousKey($user, $recaller) ? $user : null;
    }

    private function reissueWhenHashedUnderAPreviousKey(Authenticatable $user, Recaller $recaller): bool
    {
        $password = $user->getAuthPassword();

        if (! is_string($password) || ! $this->matchesAPreviousKey($password, $recaller->hash())) {
            return false;
        }

        $this->queueRecallerCookie($user);

        return true;
    }

    /** Laravel's own hashPasswordForCookie, under another key, so the hash format stays Laravel's. */
    private function hashPasswordForCookieUnder(string $key, string $passwordHash): string
    {
        $encryptingKey = $this->hashKey;
        $this->hashKey = $key;

        try {
            return $this->hashPasswordForCookie($passwordHash);
        } finally {
            $this->hashKey = $encryptingKey;
        }
    }
}
