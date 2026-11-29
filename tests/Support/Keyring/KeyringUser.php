<?php

// Test model: a user who can log in with a session and a remember-me cookie, for the keyring tests.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Foundation\Auth\User;

final class KeyringUser extends User
{
    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}
