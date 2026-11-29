<?php

// Laravel's AuthenticateSession (auth.session) while an APP_KEY rotation is under way (M6-D10): a session's stored
// password hash, or a remember-me cookie's, made under a previous key is accepted as well, and Laravel then stores
// the hash again under the encrypting key at the end of the request. It accepts previous keys only through the
// keyring guard; bound only with APP_PREVIOUS_KEYS set, and an app's own binding registers later and wins.

namespace Moonrise\Runtime\Keyring;

use Illuminate\Session\Middleware\AuthenticateSession;

final class KeyringAuthenticateSession extends AuthenticateSession
{
    protected function validatePasswordHash($passwordHash, $storedValue)
    {
        return parent::validatePasswordHash($passwordHash, $storedValue) || $this->matchesAPreviousKey($passwordHash, $storedValue);
    }

    private function matchesAPreviousKey(mixed $passwordHash, mixed $storedValue): bool
    {
        $guard = $this->auth->guard();

        return $guard instanceof KeyringSessionGuard && is_string($passwordHash) && is_string($storedValue) && $guard->matchesAPreviousKey($passwordHash, $storedValue);
    }
}
