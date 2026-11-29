<?php

// Unit tests for the keyring-aware SerializableClosure signer (M6-D10): it signs with the encrypting key, verifies
// against every accepted key, and replaces only Laravel's own signer for the encrypting key, never an app's.

namespace Moonrise\Runtime\Tests\Unit\Keyring;

use Illuminate\Config\Repository;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Signers\Hmac;
use Moonrise\Runtime\Keyring\AcceptedKeys;
use Moonrise\Runtime\Keyring\KeyringClosureSigner;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KeyringClosureSignerTest extends TestCase
{
    private mixed $signerBefore;

    protected function setUp(): void
    {
        $this->signerBefore = Signed::$signer;
    }

    protected function tearDown(): void
    {
        Signed::$signer = $this->signerBefore;
    }

    #[Test]
    public function it_signs_with_the_encrypting_key_and_verifies_against_every_accepted_key(): void
    {
        $signer = KeyringClosureSigner::forKeys($this->keys(Keys::A, [Keys::B]));

        $this->assertSame((new Hmac(Keys::bytes(Keys::A)))->sign('payload'), $signer->sign('payload'));
        $this->assertTrue($signer->verify((new Hmac(Keys::bytes(Keys::A)))->sign('payload')));
        $this->assertTrue($signer->verify((new Hmac(Keys::bytes(Keys::B)))->sign('payload')));
        $this->assertFalse($signer->verify((new Hmac(Keys::bytes(Keys::C)))->sign('payload')));
    }

    #[Test]
    public function it_replaces_laravels_signer_for_the_encrypting_key(): void
    {
        Signed::$signer = new Hmac(Keys::bytes(Keys::A));

        KeyringClosureSigner::installOverLaravels($this->keys(Keys::A, [Keys::B]));

        $this->assertInstanceOf(KeyringClosureSigner::class, Signed::$signer);
    }

    #[Test]
    public function it_leaves_a_signer_for_another_key_alone(): void
    {
        Signed::$signer = $apps = new Hmac('the-apps-own-closure-key');

        KeyringClosureSigner::installOverLaravels($this->keys(Keys::A, [Keys::B]));

        $this->assertSame($apps, Signed::$signer);
    }

    #[Test]
    public function it_leaves_an_apps_own_signer_class_alone(): void
    {
        Signed::$signer = $apps = new class(Keys::bytes(Keys::A)) extends Hmac {};

        KeyringClosureSigner::installOverLaravels($this->keys(Keys::A, [Keys::B]));

        $this->assertSame($apps, Signed::$signer);
    }

    #[Test]
    public function it_installs_nothing_without_previous_keys_or_without_a_signer(): void
    {
        Signed::$signer = $laravels = new Hmac(Keys::bytes(Keys::A));
        KeyringClosureSigner::installOverLaravels($this->keys(Keys::A, []));
        $this->assertSame($laravels, Signed::$signer);

        Signed::$signer = null;
        KeyringClosureSigner::installOverLaravels($this->keys(Keys::A, [Keys::B]));
        $this->assertNull(Signed::$signer);
    }

    /** @param list<string> $previous */
    private function keys(string $current, array $previous): AcceptedKeys
    {
        return AcceptedKeys::fromConfig(new Repository(['app' => ['key' => $current, 'previous_keys' => $previous]]));
    }
}
