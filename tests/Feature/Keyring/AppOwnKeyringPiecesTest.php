<?php

// Feature tests for an app that replaces the keyring pieces with its own (M6-D10): its session guard, its
// AuthenticateSession and its closure signer stay in charge even with APP_PREVIOUS_KEYS set, and moonrise:capabilities
// names each of its classes, so the control plane can refuse a rotation the app would not survive.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Signers\Hmac;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\Support\Keyring\AppAuthenticateSession;
use Moonrise\Runtime\Tests\Support\Keyring\AppOwnKeyringProvider;
use Moonrise\Runtime\Tests\Support\Keyring\AppSessionGuard;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class AppOwnKeyringPiecesTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class, AppOwnKeyringProvider::class];
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', Keys::A);
        $app['config']->set('app.previous_keys', [Keys::B]);
    }

    #[Test]
    public function the_apps_own_pieces_stay_in_charge(): void
    {
        $this->assertInstanceOf(AppSessionGuard::class, Auth::guard('web'));
        $this->assertInstanceOf(AppAuthenticateSession::class, $this->app->make(AuthenticateSession::class));
        $this->assertSame(Hmac::class, Signed::$signer::class);
    }

    #[Test]
    public function capabilities_name_the_apps_own_classes(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($stream));

        $this->artisan('moonrise:capabilities')->assertExitCode(0);

        rewind($stream);
        $line = (array) json_decode(trim((string) stream_get_contents($stream)), true);
        $this->assertSame([1, false, false, false], [$line['previousKeys'], $line['guard'], $line['authenticateSession'], $line['closureSigner']]);
        $this->assertSame([AppSessionGuard::class, AppAuthenticateSession::class, Hmac::class], [$line['guardClass'], $line['authenticateSessionClass'], $line['closureSignerClass']]);
    }
}
