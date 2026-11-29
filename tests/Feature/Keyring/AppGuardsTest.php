<?php

// Feature tests for an app's guards next to the keyring (M6-D10): a session guard an app registers from a
// resolving('auth') callback stays in charge however the callbacks are ordered, and a stateful guard of the app's
// own that is no SessionGuard makes moonrise:capabilities answer "not the keyring's", naming it.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Illuminate\Support\Facades\Auth;
use Moonrise\Runtime\Keyring\KeyringSessionGuard;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\Support\Keyring\AdminGuard;
use Moonrise\Runtime\Tests\Support\Keyring\AdminGuardProvider;
use Moonrise\Runtime\Tests\Support\Keyring\AppSessionGuard;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use Moonrise\Runtime\Tests\Support\Keyring\SessionGuardWhileAuthResolves;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class AppGuardsTest extends TestCase
{
    /** @var list<class-string> */
    private array $appProviders = [];

    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class, ...$this->appProviders];
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', Keys::A);
        $app['config']->set('app.previous_keys', [Keys::B]);
    }

    #[Test]
    public function a_session_guard_registered_while_auth_resolves_stays_in_charge(): void
    {
        $this->appProviders = [SessionGuardWhileAuthResolves::class];
        $this->refreshApplication();

        $this->assertInstanceOf(AppSessionGuard::class, Auth::guard('web'));
    }

    #[Test]
    public function a_stateful_guard_that_is_no_session_guard_is_named_by_the_probe(): void
    {
        $this->appProviders = [AdminGuardProvider::class];
        $this->refreshApplication();
        $this->assertInstanceOf(KeyringSessionGuard::class, Auth::guard('web'));

        $stream = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($stream));

        $this->artisan('moonrise:capabilities')->assertExitCode(0);

        rewind($stream);
        $line = (array) json_decode(trim((string) stream_get_contents($stream)), true);
        $this->assertSame([false, AdminGuard::class], [$line['guard'], $line['guardClass']]);
    }
}
