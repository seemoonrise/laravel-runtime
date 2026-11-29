<?php

// The accept release of an APP_KEY rotation (M6-D10 step 1): A still encrypts and B is accepted, so anything a
// process that already switched to B made (a session, a cookie, a signed closure) keeps working here.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Moonrise\Runtime\Tests\Support\Keyring\Keys;

final class AcceptReleaseKeyringTest extends KeyringRotationTestCase
{
    protected static function encryptingKey(): string
    {
        return Keys::A;
    }

    protected static function acceptedKey(): string
    {
        return Keys::B;
    }
}
