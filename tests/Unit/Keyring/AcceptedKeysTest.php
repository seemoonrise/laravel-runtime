<?php

// Unit tests for the accepted keys as config holds them (app.key and app.previous_keys, from APP_KEY and
// APP_PREVIOUS_KEYS): the previous keys exclude the encrypting one and empty entries, and each key's bytes are
// decoded as Laravel's encrypter decodes them.

namespace Moonrise\Runtime\Tests\Unit\Keyring;

use Illuminate\Config\Repository;
use Moonrise\Runtime\Keyring\AcceptedKeys;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AcceptedKeysTest extends TestCase
{
    #[Test]
    public function previous_keys_leave_out_the_encrypting_key_blanks_and_repeats(): void
    {
        $keys = $this->keys(Keys::A, [Keys::B, '', Keys::A, Keys::B, ' ']);

        $this->assertSame(Keys::A, $keys->current);
        $this->assertSame([Keys::B], $keys->previous);
        $this->assertTrue($keys->hasPrevious());
    }

    #[Test]
    public function a_comma_separated_setting_is_read_too(): void
    {
        $this->assertSame([Keys::B, Keys::C], $this->keys(Keys::A, Keys::B.','.Keys::C)->previous);
    }

    #[Test]
    public function without_previous_keys_there_is_no_keyring(): void
    {
        $this->assertFalse($this->keys(Keys::A, [])->hasPrevious());
        $this->assertFalse($this->keys(Keys::A, null)->hasPrevious());
    }

    #[Test]
    public function without_an_encrypting_key_there_is_no_keyring(): void
    {
        $this->assertFalse($this->keys(null, [Keys::B])->hasPrevious());
    }

    #[Test]
    public function keys_decode_as_the_encrypter_decodes_them(): void
    {
        $this->assertSame(str_repeat('a', 32), AcceptedKeys::bytes(Keys::A));
        $this->assertSame('AckfSECXIvnK5r28GVIWUAxmbBSjTsmF', AcceptedKeys::bytes('AckfSECXIvnK5r28GVIWUAxmbBSjTsmF'));
    }

    /** @param list<string>|string|null $previous */
    private function keys(?string $current, array|string|null $previous): AcceptedKeys
    {
        return AcceptedKeys::fromConfig(new Repository(['app' => ['key' => $current, 'previous_keys' => $previous]]));
    }
}
