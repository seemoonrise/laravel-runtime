<?php

// SerializableClosure's signer while an APP_KEY rotation is under way (M6-D10): it signs with the encrypting key and
// verifies against every accepted key, so a delayed closure, a retried closure job or a stored batch callback signed
// before the switch still runs, and one signed under any other key is still refused. It is composed of
// SerializableClosure's own Hmac signers, so the signature format is theirs. It replaces only Laravel's own signer
// for the encrypting key; an app's own signer (SerializableClosure::setSecretKey with another key, or its own class)
// is left in charge.

namespace Moonrise\Runtime\Keyring;

use Laravel\SerializableClosure\Contracts\Signer;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Signers\Hmac;
use ReflectionProperty;

final readonly class KeyringClosureSigner implements Signer
{
    /** @param list<Hmac> $previous */
    private function __construct(
        private Hmac $current,
        private array $previous,
    ) {}

    public static function forKeys(AcceptedKeys $keys): self
    {
        return new self(
            new Hmac(AcceptedKeys::bytes((string) $keys->current)),
            array_map(fn (string $key) => new Hmac(AcceptedKeys::bytes($key)), $keys->previous),
        );
    }

    /** Called right after Laravel's EncryptionServiceProvider set its signer, and before any app provider runs. */
    public static function installOverLaravels(AcceptedKeys $keys): void
    {
        if (! $keys->hasPrevious() || ! self::laravelsSignerIsInPlace((string) $keys->current)) {
            return;
        }

        Signed::$signer = self::forKeys($keys);
    }

    /** @param string $serializable */
    public function sign($serializable): array
    {
        return $this->current->sign($serializable);
    }

    /** @param array{serializable: string, hash: string} $signature */
    public function verify($signature): bool
    {
        foreach ([$this->current, ...$this->previous] as $signer) {
            if ($signer->verify($signature)) {
                return true;
            }
        }

        return false;
    }

    private static function laravelsSignerIsInPlace(string $currentKey): bool
    {
        $signer = Signed::$signer;

        if (! $signer instanceof Hmac || $signer::class !== Hmac::class) {
            return false;
        }

        return hash_equals(AcceptedKeys::bytes($currentKey), (string) (new ReflectionProperty(Hmac::class, 'secret'))->getValue($signer));
    }
}
