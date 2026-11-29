<?php

// Feature tests for when the keyring pieces (M6-D10) are bound: only with APP_PREVIOUS_KEYS set, and then the session
// guard keeps Laravel's own session key and cookie name, so the release that binds it logs nobody out. Without
// previous keys every piece is Laravel's own. moonrise:capabilities reports what is in effect.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Composer\InstalledVersions;
use Illuminate\Auth\SessionGuard;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Signers\Hmac;
use Moonrise\Runtime\Keyring\KeyringAuthenticateSession;
use Moonrise\Runtime\Keyring\KeyringClosureSigner;
use Moonrise\Runtime\Keyring\KeyringSessionGuard;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Keyring\ContractAuthenticateSession;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use Moonrise\Runtime\Tests\Support\Keyring\RouteOwnAuthenticateSession;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineRoute;
use PHPUnit\Framework\Attributes\Test;

final class KeyringBindingTest extends TestCase
{
    private bool $withPreviousKeys = true;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', Keys::A);
        $app['config']->set('app.previous_keys', $this->withPreviousKeys ? [Keys::B] : []);
    }

    #[Test]
    public function with_previous_keys_all_three_pieces_are_the_keyrings(): void
    {
        $this->assertInstanceOf(KeyringSessionGuard::class, Auth::guard('web'));
        $this->assertInstanceOf(KeyringAuthenticateSession::class, $this->app->make(AuthenticateSession::class));
        $this->assertInstanceOf(KeyringClosureSigner::class, Signed::$signer);
    }

    #[Test]
    public function the_keyring_guard_keeps_laravels_session_key_and_cookie_name(): void
    {
        $this->assertSame('login_web_'.sha1(SessionGuard::class), Auth::guard('web')->getName());
        $this->assertSame('remember_web_'.sha1(SessionGuard::class), Auth::guard('web')->getRecallerName());
    }

    #[Test]
    public function without_previous_keys_every_piece_is_laravels_own(): void
    {
        $this->withPreviousKeys = false;
        $this->refreshApplication();

        $this->assertSame(SessionGuard::class, Auth::guard('web')::class);
        $this->assertSame(AuthenticateSession::class, $this->app->make(AuthenticateSession::class)::class);
        $this->assertSame(Hmac::class, Signed::$signer::class);
    }

    #[Test]
    public function capabilities_report_the_keyring_in_effect(): void
    {
        $this->assertSame([
            'moonrise' => 'capabilities',
            'runtime' => InstalledVersions::getPrettyVersion('moonrise/laravel'),
            'previousKeys' => 1,
            'guard' => true,
            'authenticateSession' => true,
            'closureSigner' => true,
            'guardClass' => KeyringSessionGuard::class,
            'authenticateSessionClass' => KeyringAuthenticateSession::class,
            'closureSignerClass' => KeyringClosureSigner::class,
        ], $this->capabilities());
    }

    #[Test]
    public function capabilities_without_previous_keys_name_laravels_classes(): void
    {
        $this->withPreviousKeys = false;
        $this->refreshApplication();

        $line = $this->capabilities();

        $this->assertSame([0, false, false, false], [$line['previousKeys'], $line['guard'], $line['authenticateSession'], $line['closureSigner']]);
        $this->assertSame([SessionGuard::class, AuthenticateSession::class, Hmac::class], [$line['guardClass'], $line['authenticateSessionClass'], $line['closureSignerClass']]);
    }

    #[Test]
    #[DefineRoute('routesThroughAuthSession')]
    public function capabilities_check_what_the_routes_run(): void
    {
        $this->assertSame([true, KeyringAuthenticateSession::class], [$this->capabilities()['authenticateSession'], $this->capabilities()['authenticateSessionClass']]);
    }

    #[Test]
    #[DefineRoute('routesThroughAuthSession')]
    #[DefineRoute('routeThroughItsOwnAuthenticateSession')]
    public function capabilities_name_an_authenticate_session_a_route_names_by_class(): void
    {
        $line = $this->capabilities();

        $this->assertSame([false, RouteOwnAuthenticateSession::class], [$line['authenticateSession'], $line['authenticateSessionClass']]);
    }

    #[Test]
    #[DefineRoute('aliasToItsOwnSessionCheckAndARouteNamingLaravels')]
    public function capabilities_name_an_auth_session_alias_that_implements_the_contract_itself(): void
    {
        $line = $this->capabilities();

        $this->assertSame([false, ContractAuthenticateSession::class], [$line['authenticateSession'], $line['authenticateSessionClass']]);
    }

    protected function aliasToItsOwnSessionCheckAndARouteNamingLaravels($router): void
    {
        $router->aliasMiddleware('auth.session', ContractAuthenticateSession::class);
        $router->middleware(['web', AuthenticateSession::class])->get('/billing', fn () => 'ok');
    }

    protected function routesThroughAuthSession($router): void
    {
        $router->middleware(['web', 'auth', 'auth.session'])->get('/dashboard', fn () => 'ok');
    }

    protected function routeThroughItsOwnAuthenticateSession($router): void
    {
        $router->middleware(['web', 'auth', RouteOwnAuthenticateSession::class])->get('/team', fn () => 'ok');
    }

    /** @return array<string, mixed> */
    private function capabilities(): array
    {
        $stream = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($stream));

        $this->artisan('moonrise:capabilities')->assertExitCode(0);

        rewind($stream);

        return (array) json_decode(trim((string) stream_get_contents($stream)), true);
    }
}
