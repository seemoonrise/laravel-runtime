<?php

// `php artisan moonrise:capabilities`, the probe a rotation's accept step and every candidate release run on the
// workload's image (M6-D10): one JSON line with this image's moonrise/laravel version and whether the keyring session
// guard, AuthenticateSession and closure signer are the ones in effect, naming the class that is when one is not
// (an app's own, or Laravel's while APP_PREVIOUS_KEYS is unset). Run it with the candidate's configuration: the
// pieces are bound only while there is a previous key.
//   {"moonrise":"capabilities","runtime":"1.4.0","previousKeys":1,"guard":true,"authenticateSession":true,
//    "closureSigner":true,"guardClass":"...","authenticateSessionClass":"...","closureSignerClass":"..."}

namespace Moonrise\Runtime\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\AuthenticateSession;
use Laravel\SerializableClosure\Serializers\Signed;
use Moonrise\Runtime\Keyring\AcceptedKeys;
use Moonrise\Runtime\Keyring\KeyringAuthenticateSession;
use Moonrise\Runtime\Keyring\KeyringClosureSigner;
use Moonrise\Runtime\Keyring\KeyringSessionGuard;
use Moonrise\Runtime\Logging\LogLine;

final class CapabilitiesCommand extends Command
{
    protected $signature = 'moonrise:capabilities';

    protected $description = 'Report this image\'s Moonrise runtime version and the APP_KEY keyring pieces in effect';

    public function handle(Config $config, AuthFactory $auth, Router $router, LogLine $log): int
    {
        $guardClass = $this->sessionGuardClass($config, $auth);
        $middlewareClass = $this->authenticateSessionClass($router);
        $signerClass = Signed::$signer === null ? null : Signed::$signer::class;

        $log->write('capabilities', [
            'runtime' => InstalledVersions::isInstalled('moonrise/laravel') ? InstalledVersions::getPrettyVersion('moonrise/laravel') : null,
            'previousKeys' => count(AcceptedKeys::fromConfig($config)->previous),
            'guard' => $guardClass === KeyringSessionGuard::class,
            'authenticateSession' => $middlewareClass === KeyringAuthenticateSession::class,
            'closureSigner' => $signerClass === KeyringClosureSigner::class,
            'guardClass' => $guardClass,
            'authenticateSessionClass' => $middlewareClass,
            'closureSignerClass' => $signerClass,
        ]);

        return self::SUCCESS;
    }

    /**
     * The class of every stateful guard the app configures (Laravel's session guard, or any guard of the app's own
     * that keeps a login): the keyring's only when all of them are. Stateless guards (tokens, Sanctum's) keep nothing
     * keyed to APP_KEY.
     */
    private function sessionGuardClass(Config $config, AuthFactory $auth): ?string
    {
        $classes = [];

        foreach (array_keys((array) $config->get('auth.guards', [])) as $name) {
            $guard = $auth->guard($name);

            if ($guard instanceof StatefulGuard) {
                $classes[] = $guard::class;
            }
        }

        $others = array_values(array_diff(array_unique($classes), [KeyringSessionGuard::class]));

        return $others[0] ?? ($classes === [] ? null : KeyringSessionGuard::class);
    }

    /**
     * What the app runs as AuthenticateSession: the auth.session alias resolves through the container (where the
     * keyring's is bound), but the alias can name the app's own class, and a route can name its own subclass, as
     * Jetstream's do, which no binding replaces. The keyring's only when every one of them is.
     */
    private function authenticateSessionClass(Router $router): string
    {
        $classes = array_values(array_unique(array_map(fn (string $class) => $this->laravel->make($class)::class, $this->authenticateSessionsOnRoutes($router))));
        $others = array_values(array_diff($classes, [KeyringAuthenticateSession::class]));

        return $others[0] ?? $classes[0];
    }

    /**
     * The auth.session alias's class, and every session check a route runs: Laravel's AuthenticateSession or
     * anything else that implements its AuthenticatesSessions contract.
     *
     * @return non-empty-list<class-string>
     */
    private function authenticateSessionsOnRoutes(Router $router): array
    {
        $classes = [$router->getMiddleware()['auth.session'] ?? AuthenticateSession::class];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            foreach ($router->gatherRouteMiddleware($route) as $middleware) {
                $class = is_string($middleware) ? explode(':', $middleware, 2)[0] : null;

                if ($class !== null && (is_a($class, AuthenticateSession::class, true) || is_a($class, AuthenticatesSessions::class, true))) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }
}
