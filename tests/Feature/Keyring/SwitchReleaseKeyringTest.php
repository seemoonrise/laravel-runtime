<?php

// The switch release of an APP_KEY rotation (M6-D10 step 2): B encrypts and A stays accepted, so nobody is logged
// out and every closure signed before the switch still runs.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Moonrise\Runtime\Tests\Support\Keyring\Keys;

final class SwitchReleaseKeyringTest extends KeyringRotationTestCase
{
    protected static function encryptingKey(): string
    {
        return Keys::B;
    }

    protected static function acceptedKey(): string
    {
        return Keys::A;
    }
}
