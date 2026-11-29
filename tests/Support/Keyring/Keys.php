<?php

// Test keys for M6-D10's APP_KEY rotation: A and B take turns encrypting and being accepted; C is in neither position.

namespace Moonrise\Runtime\Tests\Support\Keyring;

final class Keys
{
    public const string A = 'base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=';

    public const string B = 'base64:YmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmJiYmI=';

    public const string C = 'base64:Y2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2M=';

    /** The bytes a key names, as Laravel's encrypter and SerializableClosure use them. */
    public static function bytes(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }
}
