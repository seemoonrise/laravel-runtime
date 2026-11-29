<?php

// The keyring outside the encrypter (M6-D10), proven for one position of an APP_KEY rotation: the subclasses run it
// with A encrypting and B accepted (the accept release), and with B encrypting and A accepted (the switch release).
// A session and a remember-me cookie made under the other key stay logged in and are re-issued under the encrypting
// one; a delayed closure, a retried closure job and a batch `then` callback signed under the other key run; anything
// under a key in neither position (C) is refused. The keys are configured before any provider registers, as a real
// process reads them from APP_KEY and APP_PREVIOUS_KEYS.

namespace Moonrise\Runtime\Tests\Feature\Keyring;

use Illuminate\Auth\SessionGuard;
use Illuminate\Bus\Batch;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\SerializableClosure\Exceptions\InvalidSignatureException;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Signers\Hmac;
use Moonrise\Runtime\Tests\Support\Keyring\KeyringBatchJob;
use Moonrise\Runtime\Tests\Support\Keyring\KeyringUser;
use Moonrise\Runtime\Tests\Support\Keyring\Keys;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

abstract class KeyringRotationTestCase extends TestCase
{
    use RoutesQueues;

    private const string MARKER = 'moonrise-keyring-ran';

    abstract protected static function encryptingKey(): string;

    abstract protected static function acceptedKey(): string;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', static::encryptingKey());
        $app['config']->set('app.previous_keys', [static::acceptedKey()]);
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];
        $config->set('auth.providers.users.model', KeyringUser::class);
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'database');
        $config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $config->set('queue.batching', ['database' => 'testing', 'table' => 'job_batches']);
        $config->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['web', 'auth', 'auth.session'])->get('/whoami', fn () => (string) auth()->id());
        $router->get('/login', fn () => 'login page')->name('login');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->string('remember_token')->nullable();
        });
        $this->createQueueTables();
        $this->createFailedJobsTable();
    }

    #[Test]
    public function a_session_made_under_the_other_key_stays_logged_in_and_is_reissued(): void
    {
        $user = $this->user();

        $response = $this->withSession([$this->sessionKey() => $user->id, 'password_hash_web' => $this->passwordHashUnder(static::acceptedKey(), $user)])->get('/whoami');

        $response->assertOk()->assertSee((string) $user->id);
        $this->assertSame($this->passwordHashUnder(static::encryptingKey(), $user), session('password_hash_web'));
    }

    #[Test]
    public function a_remember_me_cookie_made_under_the_other_key_stays_logged_in_and_is_reissued(): void
    {
        $user = $this->user();

        $response = $this->rememberedUnder(static::acceptedKey(), $user, $this->passwordHashUnder(static::acceptedKey(), $user));

        $response->assertOk()->assertSee((string) $user->id);
        $this->assertSame(
            "{$user->id}|remember-me|".$this->passwordHashUnder(static::encryptingKey(), $user),
            $response->getCookie($this->recallerName())?->getValue(),
        );
    }

    #[Test]
    public function a_session_under_a_key_in_neither_position_is_logged_out(): void
    {
        $user = $this->user();

        $response = $this->withSession([$this->sessionKey() => $user->id, 'password_hash_web' => $this->passwordHashUnder(Keys::C, $user)])->get('/whoami');

        $response->assertRedirect('/login');
    }

    #[Test]
    public function a_remember_me_hash_under_a_key_in_neither_position_does_not_log_in(): void
    {
        $user = $this->user();

        $this->rememberedUnder(static::encryptingKey(), $user, $this->passwordHashUnder(Keys::C, $user))->assertRedirect('/login');
    }

    #[Test]
    public function a_delayed_closure_signed_under_the_other_key_runs(): void
    {
        $this->signedOnlyUnder(static::acceptedKey(), function (): void {
            Bus::dispatch(CallQueuedClosure::create(fn () => Cache::put('moonrise-keyring-ran', 'delayed'))->delay(now()->addMinutes(5)));
        });

        $this->travel(6)->minutes();
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertNoJobFailed();
        $this->assertSame('delayed', Cache::get(self::MARKER));
    }

    #[Test]
    public function a_retried_closure_job_signed_under_the_other_key_runs(): void
    {
        $this->signedOnlyUnder(static::acceptedKey(), function (): void {
            Queue::connection('database')->push(CallQueuedClosure::create(fn () => Cache::put('moonrise-keyring-ran', 'retried')));
        });
        $uuid = $this->moveTheQueuedJobToFailedJobs();

        Artisan::call('queue:retry', ['id' => [$uuid]]);
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertNoJobFailed();
        $this->assertSame('retried', Cache::get(self::MARKER));
    }

    #[Test]
    public function a_batch_then_callback_signed_under_the_other_key_runs(): void
    {
        // SerializableClosure reads a closure's code from its line, so the callback has a line of its own.
        $batch = $this->signedOnlyUnder(static::acceptedKey(), function (): Batch {
            $then = fn () => Cache::put('moonrise-keyring-ran', 'then');

            return Bus::batch([new KeyringBatchJob])->then($then)->onConnection('database')->dispatch();
        });

        $this->assertCount(1, Bus::findBatch($batch->id)->options['then'] ?? [], 'The batch\'s stored callbacks could not be read (Laravel 13 drops options it cannot unserialize).');
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertNoJobFailed();
        $this->assertSame('then', Cache::get(self::MARKER));
    }

    #[Test]
    public function a_closure_is_signed_with_the_encrypting_key(): void
    {
        $serialized = serialize(new SerializableClosure(fn () => 'signed'));

        $this->assertSame('signed', $this->signedOnlyUnder(static::encryptingKey(), fn () => unserialize($serialized)()));
        $this->expectException(InvalidSignatureException::class);
        $this->signedOnlyUnder(static::acceptedKey(), fn () => unserialize($serialized));
    }

    #[Test]
    public function a_closure_signed_under_a_key_in_neither_position_is_refused(): void
    {
        $serialized = $this->signedOnlyUnder(Keys::C, fn () => serialize(new SerializableClosure(fn () => 'forged')));

        $this->expectException(InvalidSignatureException::class);

        unserialize($serialized);
    }

    #[Test]
    public function a_queued_closure_signed_under_a_key_in_neither_position_never_runs(): void
    {
        $this->signedOnlyUnder(Keys::C, function (): void {
            Queue::connection('database')->push(CallQueuedClosure::create(fn () => Cache::put('moonrise-keyring-ran', 'forged')));
        });

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

        $this->assertNull(Cache::get(self::MARKER));
        $this->assertStringContainsString(InvalidSignatureException::class, (string) DB::table('failed_jobs')->value('exception'));
    }

    private function assertNoJobFailed(): void
    {
        $exception = DB::table('failed_jobs')->value('exception');

        $this->assertNull($exception, 'A job failed: '.strtok((string) $exception, "\n"));
    }

    private function user(): KeyringUser
    {
        return KeyringUser::create(['email' => 'user@example.com', 'password' => Hash::make('secret'), 'remember_token' => 'remember-me']);
    }

    /** What Laravel's own guard stores (password_hash_web) and puts in the remember-me cookie, under one key. */
    private function passwordHashUnder(string $key, KeyringUser $user): string
    {
        $guard = new SessionGuard('web', $this->app['auth']->createUserProvider('users'), $this->app['session.store'], hashKey: $key);

        return $guard->hashPasswordForCookie($user->getAuthPassword());
    }

    /** A request carrying a remember-me cookie encrypted under $key (as a process with that key would have set it). */
    private function rememberedUnder(string $key, KeyringUser $user, string $passwordHash): TestResponse
    {
        $bytes = Keys::bytes($key);
        $value = (new Encrypter($bytes, 'AES-256-CBC'))->encrypt(CookieValuePrefix::create($this->recallerName(), $bytes)."{$user->id}|remember-me|{$passwordHash}", false);

        return $this->withUnencryptedCookie($this->recallerName(), $value)->get('/whoami');
    }

    private function sessionKey(): string
    {
        return 'login_web_'.sha1(SessionGuard::class);
    }

    private function recallerName(): string
    {
        return 'remember_web_'.sha1(SessionGuard::class);
    }

    /** Runs $work as a process that knows only $key would: closures signed and verified with it alone. */
    private function signedOnlyUnder(string $key, \Closure $work): mixed
    {
        $keyring = Signed::$signer;
        Signed::$signer = new Hmac(Keys::bytes($key));

        try {
            return $work();
        } finally {
            Signed::$signer = $keyring;
        }
    }

    private function moveTheQueuedJobToFailedJobs(): string
    {
        $job = DB::table('jobs')->first();
        DB::table('jobs')->delete();
        $uuid = (string) json_decode($job->payload, true)['uuid'];

        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => $job->payload, 'exception' => 'RuntimeException: the first try', 'failed_at' => now()]);

        return $uuid;
    }
}
