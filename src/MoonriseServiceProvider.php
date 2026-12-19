<?php

// Registers Moonrise's runtime pieces with Laravel: the runtime config, the edge middleware on every request (the
// health check's release header, the edge-origin check, the client IP, the viewer host), URL generation and trusted
// proxies behind the edge, the "moonrise" queue driver (its connection registered when the app has none, its routes
// checked at boot, its payloads stamped with their logical queue, SQS's size limit enforced), the queue Lambdas' handler pointed past the router, and the drain coordinator behind
// moonrise:drain (built only when a worker task asks for it), moonrise:work, moonrise:deploy-commands, and, in queue workers started by
// bin/moonrise-worker, the readiness round trip, the job lines and the protection gate (ProtectedPop). M6: the named
// database, Redis and disk bindings from MOONRISE_DATABASE_*, MOONRISE_CACHE_* and MOONRISE_BUCKET_* (an app's own
// entries win), ACL-free uploads on those buckets, the APP_KEY keyring pieces while APP_PREVIOUS_KEYS is set (an
// app's own guard, AuthenticateSession or closure signer wins), moonrise:assets:publish, moonrise:capabilities, (R-MD-5) moonrise:queue-clear and (R90) moonrise:data:load. M8:
// the web-ready line of each web task's first healthy /up.

namespace Moonrise\Runtime;

use Bref\LaravelBridge\Queue\QueueHandler as BrefQueueHandler;
use Illuminate\Auth\AuthManager;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\ServiceProvider;
use Moonrise\Runtime\Assets\AssetBucket;
use Moonrise\Runtime\Console\CapabilitiesCommand;
use Moonrise\Runtime\Console\DataLoadCommand;
use Moonrise\Runtime\Console\DeadLettersCommand;
use Moonrise\Runtime\Console\DeployCommandsCommand;
use Moonrise\Runtime\Console\DrainCommand;
use Moonrise\Runtime\Console\FailedJobsCommand;
use Moonrise\Runtime\Console\PublishAssetsCommand;
use Moonrise\Runtime\Console\QueueClearCommand;
use Moonrise\Runtime\Console\RetryCommand as GenerationRetryCommand;
use Moonrise\Runtime\Console\WorkCommand;
use Moonrise\Runtime\Data\ObjectDownload;
use Moonrise\Runtime\Drain\ConsumerReadiness;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\DrainCoordinatorFactory;
use Moonrise\Runtime\Drain\ProcessManager;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Drain\StopRequest;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Drain\TaskMetadata;
use Moonrise\Runtime\Http\AddReleaseHeader;
use Moonrise\Runtime\Http\EdgeSecrets;
use Moonrise\Runtime\Http\UseCloudFrontViewerAddress;
use Moonrise\Runtime\Http\UseViewerHost;
use Moonrise\Runtime\Http\VerifyEdgeOrigin;
use Moonrise\Runtime\Http\ViewerHosts;
use Moonrise\Runtime\Http\WebReadyLine;
use Moonrise\Runtime\Keyring\AcceptedKeys;
use Moonrise\Runtime\Keyring\KeyringAuthenticateSession;
use Moonrise\Runtime\Keyring\KeyringClosureSigner;
use Moonrise\Runtime\Keyring\KeyringSessionGuard;
use Moonrise\Runtime\Lambda\CommandHandler;
use Moonrise\Runtime\Lambda\FailureRecorder;
use Moonrise\Runtime\Lambda\QueueHandler as MoonriseQueueHandler;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Process\ProcessReplacement;
use Moonrise\Runtime\Process\ReplacesProcess;
use Moonrise\Runtime\Queue\ActivityListener;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Queue\IdempotentBatchFactory;
use Moonrise\Runtime\Queue\IdempotentBatchRepository;
use Moonrise\Runtime\Queue\JobLines;
use Moonrise\Runtime\Queue\LambdaQueueConnection;
use Moonrise\Runtime\Queue\LinedCallQueuedHandler;
use Moonrise\Runtime\Queue\LogicalQueueStamp;
use Moonrise\Runtime\Queue\ProtectedPop;
use Moonrise\Runtime\Queue\QueueWorkOptions;
use Moonrise\Runtime\Queue\RoutingConnector;
use Moonrise\Runtime\Queue\SqsLimits;
use Moonrise\Runtime\Queue\WorkerName;
use Moonrise\Runtime\Queue\WorkHint;
use Moonrise\Runtime\Resources\AclFreeDisks;
use Moonrise\Runtime\Resources\RegisterBindings;
use Moonrise\Runtime\Resources\ResourceBindings;

final class MoonriseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->layTheAppsConfigOverTheDefaults();
        $this->registerTheRouterConnection();
        $this->recordFailuresByGeneration();
        $this->countBatchFailuresOnce();
        $this->replaceBrefsFailureListenerOnLambda();

        $this->callAfterResolving('queue', fn (QueueManager $manager) => $this->registerQueueDriver($manager));

        $this->registerDrainCoordinator();
        $this->registerWorkerPieces();
        $this->app->bind(ReplacesProcess::class, ProcessReplacement::class);
        $this->app->bind(CommandHandler::class, fn () => new CommandHandler($this->app['config'], $this->app->make(LogLine::class), $this->app->basePath()));
        $this->app->bind(AssetBucket::class, fn () => AssetBucket::fromConfig($this->app['config']));
        $this->app->bind(ObjectDownload::class, fn () => ObjectDownload::forTheTaskRole($this->app['config']));

        $this->acceptTheWholeKeyringWhileAKeyRotates();
        $this->registerNamedBindings();
    }

    public function boot(): void
    {
        $this->refuseUnreadableQueueRoutes();
        $this->stampAndLimitQueuedPayloads();
        $this->recordLambdaFailuresDurably();
        $this->instrumentWorkersUnderTheEntrypoint();
        $this->guardEveryRequestAtTheEdge();
        $this->logTheFirstHealthyCheckOfEachWebTask();
        $this->generateUrlsForTheEdge();
        $this->trustProxiesBehindTheEdge();
        $this->pointQueueHandlersAtSqs();
        $this->registerCommands();
    }

    /**
     * The app's own config/moonrise.php wins key by key at every level (ConfigOverlay), so a partial file keeps every
     * default it leaves out; Laravel's mergeConfigFrom is one level deep. A cached configuration already holds the
     * result and is left alone, as mergeConfigFrom leaves it.
     */
    private function layTheAppsConfigOverTheDefaults(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app['config'];
        $appConfig = $config->get('moonrise', []);

        $config->set('moonrise', ConfigOverlay::over(require __DIR__.'/../config/moonrise.php', is_array($appConfig) ? $appConfig : []));
    }

    /**
     * The router must forward to the manager that owns it. Resolving app('queue') here would pick up a
     * Queue::fake() swapped in later, and a partial fake's excepted jobs would bounce between the two forever.
     */
    private function registerQueueDriver(QueueManager $manager): void
    {
        $manager->addConnector(
            RoutingConnector::DRIVER,
            fn () => new RoutingConnector($manager, $this->app['config']),
        );
    }

    /**
     * M5-D2: an app needs no config edit to adopt routing. The compiler sets QUEUE_CONNECTION=moonrise; the
     * connection it names is added here when the app's config/queue.php has none. An app's own is left alone.
     */
    private function registerTheRouterConnection(): void
    {
        $config = $this->app['config'];

        if ($config->get('queue.connections.'.RoutingConnector::DRIVER) === null) {
            $config->set('queue.connections.'.RoutingConnector::DRIVER, ['driver' => RoutingConnector::DRIVER, 'queue' => 'default']);
        }
    }

    /**
     * M5-D6: with failures kept in database-uuids, every failure writer on both targets (queue:work, Horizon, the
     * queue Lambda) records through the generation-aware store, so a duplicate is one row and a retry's failure
     * replaces its row. Other drivers are left as they are.
     */
    private function recordFailuresByGeneration(): void
    {
        $this->app->extend('queue.failer', function (mixed $failer, $app): mixed {
            if (! $failer instanceof DatabaseUuidFailedJobProvider || $failer instanceof GenerationAwareFailedJobProvider) {
                return $failer;
            }

            $config = $app['config']['queue.failed'];

            return new GenerationAwareFailedJobProvider($app['db'], $config['database'] ?? null, $config['table'] ?? 'failed_jobs');
        });
    }

    /**
     * Each job's failure counts once in its batch, however often a failure of it is delivered, and fires the batch's
     * callbacks only the first time: the repository's own factory makes every Batch it hands out.
     */
    private function countBatchFailuresOnce(): void
    {
        $this->app->extend(DatabaseBatchRepository::class, function (mixed $repository, $app): mixed {
            if (! $repository instanceof DatabaseBatchRepository || $repository instanceof IdempotentBatchRepository) {
                return $repository;
            }

            return new IdempotentBatchRepository(
                $app->make(IdempotentBatchFactory::class),
                $app->make('db')->connection($app['config']->get('queue.batching.database')),
                $app['config']->get('queue.batching.table', 'job_batches'),
            );
        });
    }

    /**
     * On Lambda, Bref's JobFailed listener writes the failure after Laravel has already deleted the message, and
     * swallows a write that failed, so a failure could be lost. Its job logging (which carries that listener) is
     * turned off before Bref boots; Moonrise's FailureRecorder and job lines take their place.
     */
    private function replaceBrefsFailureListenerOnLambda(): void
    {
        if (isset($_SERVER['LAMBDA_TASK_ROOT'])) {
            $this->app['config']->set('bref.log_jobs', false);
        }
    }

    private function recordLambdaFailuresDurably(): void
    {
        if (! isset($_SERVER['LAMBDA_TASK_ROOT'])) {
            return;
        }

        $this->app['events']->listen(JobFailed::class, fn (JobFailed $event) => $this->app->make(FailureRecorder::class)->handle($event));
    }

    /**
     * M6-D10: while APP_PREVIOUS_KEYS is set, the session guard, auth.session and SerializableClosure's signer accept
     * every listed key and issue with APP_KEY. Here in register(), right after Laravel's EncryptionServiceProvider set
     * its signer and before any app provider runs, so an app's own guard, binding or signer, registered later, wins.
     */
    private function acceptTheWholeKeyringWhileAKeyRotates(): void
    {
        $keys = AcceptedKeys::fromConfig($this->app['config']);

        if (! $keys->hasPrevious()) {
            return;
        }

        KeyringClosureSigner::installOverLaravels($keys);
        $this->app->bindIf(AuthenticateSession::class, KeyringAuthenticateSession::class);
        $this->callAfterResolving('auth', fn (AuthManager $auth) => KeyringSessionGuard::extend($auth));
    }

    /**
     * M6-D1: every resource a workload uses comes as a named binding in the real environment. Each is registered
     * where the app's config has no entry of its name, and S3 disks on those buckets send no ACL. In register(), from
     * getenv(), before any provider boots: the Redis manager keeps the config it was built with, and Laravel caches a
     * disk once built. config:cache at container start captures the result with this release's values.
     */
    private function registerNamedBindings(): void
    {
        $bindings = ResourceBindings::fromEnvironment(getenv());
        (new RegisterBindings($this->app['config']))->register($bindings);
        $this->logDefaultStorePointerNotes($bindings->notes);

        $buckets = $bindings->bucketNames();

        if ($buckets === []) {
            return;
        }

        $log = fn (): LogLine => $this->app->make(LogLine::class);
        $this->callAfterResolving('filesystem', fn (FilesystemManager $manager) => AclFreeDisks::registerOn($manager, $buckets, $log));
        $this->app->booted(fn () => $this->app->resolved('filesystem') ? AclFreeDisks::registerOn($this->app['filesystem'], $buckets, $log) : null);
    }

    /**
     * One line for each default store pointer that bound nothing (M6-D1 option (b)), written at once, so a later
     * failure to boot (app code reaching for the connection it would have registered) never hides why. Under Bref's
     * fpm the app boots on every request, so a misconfigured pointer logs on every request.
     *
     * @param  list<array{kind: string, key: ?string, outcome: string, missing: ?string}>  $notes
     */
    private function logDefaultStorePointerNotes(array $notes): void
    {
        foreach ($notes as $note) {
            $this->app->make(LogLine::class)->write('resource-default-pointer', $note);
        }
    }

    /**
     * Fail closed, as moonrise-env does: queue routes or an inventory that cannot be read, or routes that point back
     * at the router, stop the process at boot instead of misplacing the first job.
     */
    private function refuseUnreadableQueueRoutes(): void
    {
        $config = $this->app['config'];
        $connection = $config->get('queue.connections.'.RoutingConnector::DRIVER);

        RoutingConnector::placements($config, is_array($connection) ? $connection : []);
    }

    /**
     * Every routed payload carries its logical queue (M5-D3), and no payload larger than its SQS queue accepts is
     * sent (M5-D16): Laravel raises JobQueueing with the final payload before sending it.
     */
    private function stampAndLimitQueuedPayloads(): void
    {
        BaseQueue::createPayloadUsing(LogicalQueueStamp::forPayload(...));

        $this->app['events']->listen(JobQueueing::class, fn (JobQueueing $event) => (new SqsLimits($this->app['config']))->whenQueueing($event));
    }

    private function registerDrainCoordinator(): void
    {
        $this->app->bind(DrainCoordinator::class, fn () => $this->app->make(DrainCoordinatorFactory::class)->make());
    }

    private function registerWorkerPieces(): void
    {
        $this->app->singletonIf(LogLine::class, fn () => new LogLine);
        $this->app->singleton(TaskIdentity::class, fn () => new TaskMetadata(
            $this->app->make(HttpFactory::class),
            $this->app['config']->get('moonrise.ecs.metadata_uri'),
        ));
        $this->app->singleton(ConsumerReadiness::class, fn () => new ConsumerReadiness(
            $this->app['queue'],
            rtrim((string) $this->app['config']->get('moonrise.drain.state_path'), '/').'/consumer-ready',
        ));
        $this->app->singleton(ProtectionGate::class, fn () => new ProtectionGate((string) $this->app['config']->get('moonrise.drain.state_path')));
        $this->app->singleton(StopRequest::class, fn () => StopRequest::in((string) $this->app['config']->get('moonrise.drain.state_path')));
        $this->app->singleton(ProtectedPop::class, fn () => new ProtectedPop(
            $this->app->make(ProtectionGate::class),
            new WorkHint((int) $this->app['config']->get('moonrise.drain.idle_pop_seconds')),
            $this->app['queue'],
            (int) $this->app['config']->get('moonrise.drain.lease_margin_minutes'),
            (string) $this->app['config']->get('queue.default'),
        ));
        // One per process: a delivery is remembered from its start to its end. Built at the first job, once every
        // provider has booted, so whether class jobs reach LinedCallQueuedHandler is settled by then.
        $this->app->singleton(JobLines::class, fn () => new JobLines(
            $this->app->make(LogLine::class),
            $this->app->make(TaskIdentity::class),
            is_numeric($release = $this->app['config']->get('moonrise.release')) ? (int) $release : null,
            workerMaxTries: $this->queueWorkTries(),
            handlerMarksRuns: LinedCallQueuedHandler::isInstalledIn($this->app),
        ));
    }

    /** queue:work's --tries as moonrise:work passes it (queue:work's own default is 1); Horizon's are its own. */
    private function queueWorkTries(): ?int
    {
        $config = $this->app['config'];

        if (ProcessManager::fromSetting($config->get('moonrise.worker.process_manager')) !== ProcessManager::QueueWork) {
            return null;
        }

        $json = $config->get('moonrise.worker.queue_work_options');

        return (int) (QueueWorkOptions::parseOptions(is_string($json) ? $json : null)['tries'] ?? 1);
    }

    /**
     * Only in queue workers started by bin/moonrise-worker, which exports MOONRISE_WORKER_ENTRYPOINT=1. Read from the
     * real environment: config:cache ran at container start, before the entrypoint exported it.
     */
    private function instrumentWorkersUnderTheEntrypoint(): void
    {
        if (getenv('MOONRISE_WORKER_ENTRYPOINT') !== '1') {
            return;
        }

        $events = $this->app['events'];
        $events->listen(Looping::class, fn (Looping $event) => $this->app->make(ConsumerReadiness::class)->handle($event));
        LinedCallQueuedHandler::installUnlessTheAppHasItsOwn($this->app);
        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->app->make(JobLines::class)->started($event));
        $events->listen(JobAttempted::class, fn (JobAttempted $event) => $this->app->make(JobLines::class)->finished($event));

        $this->gateTheWorker(WorkerName::fromArgv($_SERVER['argv'] ?? []));
    }

    /**
     * Activity-based protection (M3-D15): this worker pops only through ProtectedPop, registered under the --name it
     * runs as once every provider has booted. A callback the app already registered for that name is left alone, so
     * the WorkerStarting check stops the worker instead of silently replacing either.
     */
    private function gateTheWorker(?string $workerName): void
    {
        if ($workerName === null) {
            return;
        }

        (new ActivityListener($this->app->make(ProtectionGate::class), $this->app->make(ProtectedPop::class)))->subscribe($this->app['events']);

        $this->app->booted(function () use ($workerName): void {
            if (ActivityListener::registeredFor($workerName) === null) {
                Worker::popUsing($workerName, $this->app->make(ProtectedPop::class));
            }
        });
    }

    /**
     * First in line, in M4-D7's order: the health check's release header wraps everything; then a direct call is
     * turned away (and an edge-verified request marked) before anything else runs; then the client IP is taken from
     * CloudFront before TrustProxies reads it; then the request is given the host the visitor used; then routing.
     * Each does nothing until its setting (release, edge secret, primary domain or public URL) is present.
     */
    private function guardEveryRequestAtTheEdge(): void
    {
        $kernel = $this->app->make(HttpKernelContract::class);

        if (! $kernel instanceof HttpKernel) {
            return;
        }

        $kernel->prependMiddleware(UseViewerHost::class);
        $kernel->prependMiddleware(UseCloudFrontViewerAddress::class);
        $kernel->prependMiddleware(VerifyEdgeOrigin::class);
        $kernel->prependMiddleware(AddReleaseHeader::class);
    }

    /**
     * M8's web-ready line, in web tasks only: a process serving HTTP (not a console process, so never a queue worker,
     * Horizon or the scheduler) inside an ECS task (so never on Lambda or in local development).
     */
    private function logTheFirstHealthyCheckOfEachWebTask(): void
    {
        if ($this->app->runningInConsole() || ! is_string($metadata = $this->app['config']->get('moonrise.ecs.metadata_uri')) || $metadata === '') {
            return;
        }

        $this->app->singleton(WebReadyLine::class, fn () => new WebReadyLine(
            $this->app->make(LogLine::class),
            $this->app->make(TaskIdentity::class),
            is_numeric($release = $this->app['config']->get('moonrise.release')) ? (int) $release : null,
            (string) $this->app['config']->get('moonrise.drain.state_path'),
        ));

        // Only a health check builds the line's pieces; every other request just asks whether one was built.
        $events = $this->app['events'];
        $events->listen(DiagnosingHealth::class, fn () => $this->app->make(WebReadyLine::class)->diagnosing());
        $events->listen(RequestHandled::class, fn (RequestHandled $event) => $this->app->resolved(WebReadyLine::class) ? $this->app->make(WebReadyLine::class)->handled($event) : null);
        $this->app->terminating(fn () => $this->app->resolved(WebReadyLine::class) ? $this->app->make(WebReadyLine::class)->terminating() : null);
    }

    /**
     * With a primary domain (M4-D7) nothing forces the root URL: a request's URLs follow the host UseViewerHost gave
     * it, and console, queue and scheduler code use APP_URL; every URL is https. Without one, an older environment's
     * MOONRISE_PUBLIC_URL still forces the root, as it always did, until the compiler writes the domains.
     */
    private function generateUrlsForTheEdge(): void
    {
        if (ViewerHosts::fromConfig($this->app['config']) !== null) {
            $this->app['url']->forceScheme('https');

            return;
        }

        $publicUrl = $this->app['config']->get('moonrise.edge.public_url');

        if (! is_string($publicUrl) || $publicUrl === '') {
            return;
        }

        $this->app['url']->forceRootUrl($publicUrl);
        $this->app['url']->forceScheme((string) parse_url($publicUrl, PHP_URL_SCHEME));
    }

    /**
     * With the edge secret set, every request was proven to come through CloudFront, and X-Forwarded-For has been
     * replaced with CloudFront's viewer address. Only that header is trusted: a visitor can still send
     * X-Forwarded-Host or -Proto, and CloudFront would pass them on.
     */
    private function trustProxiesBehindTheEdge(): void
    {
        if (! EdgeSecrets::fromConfig($this->app['config'])->isConfigured()) {
            return;
        }

        TrustProxies::at('*');
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR);
    }

    /**
     * Queue Lambdas run Moonrise's handler (or Bref's), which needs the concrete SQS connection to consume. With the
     * "moonrise" router as the default that is moonrise.lambda.queue_connection; otherwise it is the default itself.
     * Runs in boot() so it lands after Bref's own register-time binding to queue.default. Bref is optional (only
     * Lambda deployments install it); the class names are just strings until class_exists() asks.
     */
    private function pointQueueHandlersAtSqs(): void
    {
        if (! class_exists(BrefQueueHandler::class)) {
            return;
        }

        $this->app->when([BrefQueueHandler::class, MoonriseQueueHandler::class])
            ->needs('$connection')
            ->giveConfig(LambdaQueueConnection::configKey($this->app['config']));
    }

    private function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([DeployCommandsCommand::class, DrainCommand::class, WorkCommand::class, FailedJobsCommand::class, DeadLettersCommand::class, PublishAssetsCommand::class, CapabilitiesCommand::class, QueueClearCommand::class, DataLoadCommand::class]);
        $this->retryByGenerationWhileTheStoreKeepsThem();
    }

    /**
     * Laravel's queue:retry pushes a failure again and then forgets it; a retry that fails in between would lose its
     * own failure. While the generation-aware store is the bound queue.failer, Moonrise's subclass of Laravel's
     * RetryCommand takes the name (Laravel's is registered lazily by name, so the one added here wins).
     */
    private function retryByGenerationWhileTheStoreKeepsThem(): void
    {
        ConsoleApplication::starting(function (ConsoleApplication $artisan): void {
            if ($this->app['queue.failer'] instanceof GenerationAwareFailedJobProvider) {
                $artisan->resolve(GenerationRetryCommand::class);
            }
        });
    }
}
