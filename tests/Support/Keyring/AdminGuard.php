<?php

// Test guard: an app's own stateful guard that is not Laravel's SessionGuard at all (say, an admin area's), which the
// keyring cannot vouch for.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;

final class AdminGuard implements StatefulGuard
{
    use GuardHelpers;

    public function user()
    {
        return $this->user;
    }

    public function validate(array $credentials = [])
    {
        return false;
    }

    public function attempt(array $credentials = [], $remember = false)
    {
        return false;
    }

    public function once(array $credentials = [])
    {
        return false;
    }

    public function login(Authenticatable $user, $remember = false)
    {
        $this->user = $user;
    }

    public function loginUsingId($id, $remember = false)
    {
        return false;
    }

    public function onceUsingId($id)
    {
        return false;
    }

    public function viaRemember()
    {
        return false;
    }

    public function logout()
    {
        $this->user = null;
    }
}
