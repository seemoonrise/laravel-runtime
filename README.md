# moonrise/laravel

The runtime package for Laravel apps deployed with Moonrise. Moonrise runs your app on AWS (containers on ECS, and
functions on Lambda when you ask for them) and sets everything this package needs through environment variables, so
you configure none of it by hand.

An app deployed with Moonrise requires this package: add it with

```
composer require moonrise/laravel
```

and commit `composer.json` and `composer.lock`. Moonrise's container images start the app through
`vendor/bin/moonrise-env`, which this package installs, so a build without it is refused.

## What it does

- **Loads the release's configuration at start.** `bin/moonrise-env` merges the variables saved for the environment
  into the process before the app boots. It refuses to start rather than overwrite a variable that is already set.
- **Queue placement.** A `moonrise` queue connection places each job on the queue the environment's routes name
  (SQS or Redis, container or Lambda workers), and enforces SQS's delay and size limits before a push.
- **Edge checks.** Middleware refuses requests that did not come through the environment's CloudFront edge, takes
  the client address and host the visitor used from it, and answers the health check with the release number.
- **Worker draining.** `bin/moonrise-worker` and `php artisan moonrise:drain` keep a worker task protected from ECS's
  stop while its consumers are busy, and drain it once its release is retired. `moonrise:work` becomes the task's
  queue worker (Horizon or `queue:work`).
- **Named resource bindings.** Database, Redis and filesystem connections are registered from `MOONRISE_DATABASE_*`,
  `MOONRISE_CACHE_*` and `MOONRISE_BUCKET_*`; an app's own entries win. Uploads to those buckets send no ACL.
- **`APP_KEY` keyring.** While `APP_PREVIOUS_KEYS` is set, sessions and signed values made under earlier keys are
  still accepted.
- **Failed jobs and batches.** Moonrise's own subclasses of Laravel's database failed-job provider and batch
  repository record each failure once. `moonrise:failed-jobs` lists, shows, retries or forgets failed jobs, `moonrise:dead-letters`
  collects dead letters into them, and `moonrise:queue-clear` empties a queue a restored snapshot brought back.
- **Lambda.** A queue handler built on `bref/laravel-bridge` (installed by Lambda apps only).

## Requirements

PHP `^8.3`, and Laravel 12 or 13 (`illuminate/*` `^12.0|^13.0`). The package is discovered by Laravel; there is
nothing to register.

## What the package does to an app that installs it

Everything below is registered by the package's service provider (`MoonriseServiceProvider`), which Laravel discovers.

**In every app, on Moonrise or not**

- Lays your own `config/moonrise.php`, if you have one, over the package's defaults, key by key (unless the configuration is cached).
- Adds a `moonrise` queue connection and connector when your `config/queue.php` has no connection of that name. Nothing uses it unless a queue setting names it, such as `QUEUE_CONNECTION=moonrise`.
- Replaces Laravel's database-uuids failed-job provider with a subclass that keeps one row per job and records each retry generation.
- Replaces Laravel's database batch repository with a subclass that counts each job's failure once.
- Stamps the logical queue on payloads the `moonrise` router places, and refuses a push to an SQS connection whose payload is over 1 MiB or whose delay is over 900 seconds (SQS's own limits), unless the connection uses Laravel's overflow storage.
- Reads the queue routes at boot (`MOONRISE_QUEUE_ROUTES`), and stops the boot when they are set but unreadable.
- Binds the worker, drain and log-line services in the container. They do nothing until a worker or drain command runs.
- Prepends four HTTP middleware: the release header on the health check, the edge-origin check, the client address taken from CloudFront, and the viewer host. Each does nothing until its setting (a release, an edge secret, a primary domain or a public URL) is present.
- Registers named database, Redis and filesystem connections from `MOONRISE_DATABASE_*`, `MOONRISE_CACHE_*` and `MOONRISE_BUCKET_*` when those are set (none otherwise), and sends no ACL on uploads to those buckets.
- Points the Bref queue handler at the app's SQS connection, when `bref/laravel-bridge` is installed.
- In the console, registers `moonrise:deploy-commands`, `moonrise:drain`, `moonrise:work`, `moonrise:failed-jobs`, `moonrise:dead-letters`, `moonrise:assets:publish`, `moonrise:capabilities` and `moonrise:queue-clear`, and, when the app's failed jobs are in the database-uuids store, replaces `queue:retry` with a version that retries under a new generation.

**Only when its setting or environment is present**

- Accepts every key in `APP_PREVIOUS_KEYS` for sessions and signed closures while that is set, and issues with `APP_KEY`.
- Forces the URL scheme to https (with a primary domain), or the root URL and its scheme (with a public URL only).
- Trusts proxies for `X-Forwarded-For` when an edge secret is set.
- Under `LAMBDA_TASK_ROOT`, turns off Bref's job logging (`bref.log_jobs`) and records failed jobs through its own listener.
- Under `MOONRISE_WORKER_ENTRYPOINT=1` (set by `bin/moonrise-worker`), reports consumer readiness, writes job lines and gates the worker's pops on ECS task protection.
- In a web process inside an ECS task (not the console), writes a web-ready line at the task's first healthy check.

## Build assets: `php artisan moonrise:assets:publish`

Moonrise runs this as a one-off task on the release's own image. It uploads the files Vite's manifest lists
to the environment's assets bucket under `build/`, never overwriting a key.

What the build must look like:

- **The manifest is at `public/build/manifest.json`**, where laravel-vite-plugin writes it. Vite's own default,
  `public/build/.vite/manifest.json`, is refused: a dot-directory under `public/build` stops the run.
- **Nothing under `public/build` may be a symlink, a dotfile (or dot-directory) or a PHP file**, listed in the manifest
  or not. Neither `public` nor `public/build` may be a symlink either. Any of these means the build is not what Vite
  makes, so nothing is published.
- **Every listed path stays inside `public/build`.** Files the manifest does not list (sourcemaps, the manifest
  itself) are left out, not refused.
- **File names are content-hashed** (Vite's default). A key that already holds a different file fails the run rather
  than serve the old one.

The command prints one result line on stderr: `{"moonrise":"assets-publish","outcome":"published"|"refused"|"failed",...}`,
exiting 0, 78 or 1.
