<?php

// The keys a process accepts during an APP_KEY rotation (M6-D10), as config holds them: app.key encrypts and signs,
// app.previous_keys (APP_PREVIOUS_KEYS) are still accepted. The keyring pieces are bound only while there is a
// previous key. Raw values are what the session guard hashes with; bytes() is what the encrypter and
// SerializableClosure use.

namespace Moonrise\Runtime\Keyring;

use Illuminate\Contracts\Config\Repository as Config;

final readonly class AcceptedKeys
{
    /** @param list<string> $previous */
    private function __construct(
        public ?string $current,
        public array $previous,
    ) {}

    public static function fromConfig(Config $config): self
    {
        $current = $config->get('app.key');
        $current = is_string($current) && $current !== '' ? $current : null;

        return new self($current, self::previousKeys($config->get('app.previous_keys'), $current));
    }

    public function hasPrevious(): bool
    {
        return $this->current !== null && $this->previous !== [];
    }

    /** The bytes a key names, decoded as Laravel's EncryptionServiceProvider decodes it. */
    public static function bytes(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }

    /** @return list<string> */
    private static function previousKeys(mixed $setting, ?string $current): array
    {
        $keys = is_string($setting) ? explode(',', $setting) : (is_array($setting) ? $setting : []);
        $keys = array_map(fn (mixed $key) => is_string($key) ? trim($key) : '', $keys);

        return array_values(array_unique(array_filter($keys, fn (string $key) => $key !== '' && $key !== $current)));
    }
}
