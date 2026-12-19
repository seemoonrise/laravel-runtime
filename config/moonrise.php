<?php

// Runtime settings for apps deployed with Moonrise. Moonrise fills these in through environment variables.

return [

    // The release number this process belongs to (an increasing integer), stamped on every task and function by the deploy.
    'release' => env('MOONRISE_RELEASE'),

    // The config version moonrise-env merged into this process (M3-D8): its SSM chunk names and the SHA-256 of its
    // canonical bundle. For showing which version runs; never a value.
    'config' => [
        'parameters' => env('MOONRISE_CONFIG_PARAMETERS'),
        'sha256' => env('MOONRISE_CONFIG_SHA256'),
    ],

    'edge' => [
        // CloudFront adds this secret as a header on every request. Unset outside a deployment means the app isn't
        // behind Moonrise's edge (local development), and the check is off; an app deployed behind the edge
        // (MOONRISE_RELEASE and an edge address: the primary domain or the public URL) without it refuses with 503.
        'secret' => env('MOONRISE_EDGE_SECRET'),

        // The other accepted secret slot (M4-D10), set while CloudFront switches from one slot to the other. Either
        // one opens the app.
        'previous_secret' => env('MOONRISE_EDGE_SECRET_PREVIOUS'),

        // Every domain this environment answers on (its own and its CloudFront domain), comma-separated (M4-D7). A
        // request is served as the domain the visitor used only when it is one of these and the edge verified it.
        'domains' => env('MOONRISE_DOMAINS'),

        // The domain used for everything else, and the one APP_URL names; chosen explicitly. Once set, the root URL
        // is no longer forced and MOONRISE_PUBLIC_URL is ignored.
        'primary_domain' => env('MOONRISE_PRIMARY_DOMAIN'),

        // Before M4's domain list: the one address visitors use (the CloudFront domain). Generated URLs use it instead
        // of the internal host the load balancer or API Gateway passed on.
        'public_url' => env('MOONRISE_PUBLIC_URL'),

        // Paths the load balancer (and the operator's warm-up) calls directly for health checks, which never pass
        // through CloudFront. They answer without the secret, carry X-Moonrise-Release, and grant no header trust.
        'exempt' => ['up'],
    ],

    // M5-D2: where queues are placed, as the compiler writes them on every workload when the spec routes queues.
    'queues' => [
        // {"routes": {...}, "fallback": ...}: when set, the "moonrise" router places every job by these, not by
        // config/queue.php. Unreadable JSON stops the process at boot.
        'routes' => env('MOONRISE_QUEUE_ROUTES'),

        // {"sqs": [...]}: every SQS queue the environment consumes, routed or not. Read by retries and the
        // dead-letter collector, never to place a job.
        'inventory' => env('MOONRISE_QUEUE_INVENTORY'),
    ],

    'drain' => [
        // SSM parameter holding the live release, written by the deploy once the new release is serving.
        'release_parameter' => env('MOONRISE_RELEASE_PARAMETER'),

        // The worker's pid (Horizon's master, or queue:work), written by bin/moonrise-worker so the coordinator can stop it.
        'worker_pid_file' => env('MOONRISE_WORKER_PID_FILE', '/tmp/moonrise/worker.pid'),

        // Where a worker task's processes leave each other notes: consumer readiness, and (Task 4) the protection gate.
        'state_path' => env('MOONRISE_STATE_PATH', '/tmp/moonrise'),

        'tick_seconds' => (int) env('MOONRISE_DRAIN_TICK_SECONDS', 15),

        // While a consumer is waiting for protection (a want), the loop ticks this often instead.
        'want_tick_seconds' => (int) env('MOONRISE_DRAIN_WANT_TICK_SECONDS', 1),

        // Activity-based protection (M3-D15): protection is dropped once no consumer is busy and none was for this long.
        'idle_grace_seconds' => (int) env('MOONRISE_IDLE_GRACE_SECONDS', 30),

        // An idle, unprotected consumer still asks for protection this often, so due delayed jobs and expired
        // reservations get migrated by a pop.
        'idle_pop_seconds' => (int) env('MOONRISE_IDLE_POP_SECONDS', 60),

        // A consumer pops only while ECS-confirmed protection has at least this long left.
        'lease_margin_minutes' => (int) env('MOONRISE_LEASE_MARGIN_MINUTES', 5),

        // ECS refusing protection with DEPLOYMENT_BLOCKED means the service is scaling in: expected, logged once and not
        // reported. One that lasts this many minutes is reported once, because then a scale-in is stuck.
        'scale_in_refusal_report_minutes' => (int) env('MOONRISE_SCALE_IN_REFUSAL_REPORT_MINUTES', 10),

        // ECS protects a task for 1 to 2,880 minutes per call; renewing at half the lease leaves room for a slow tick.
        'lease_minutes' => 60,
        'renew_every_minutes' => 30,
    ],

    // What a worker task runs (bin/moonrise-worker, `moonrise:work`), as the compiler wrote it.
    'worker' => [
        // horizon (default) or queue-work.
        'process_manager' => env('MOONRISE_PROCESS_MANAGER'),

        // queue-work: connection:queue pairs in priority order, all on one connection.
        'queues' => env('MOONRISE_WORKER_QUEUES'),

        // queue-work: --timeout, in seconds.
        'timeout' => env('MOONRISE_WORKER_TIMEOUT'),

        // queue-work: JSON {"sleep", "tries", "backoff", "memory"}, each optional.
        'queue_work_options' => env('MOONRISE_QUEUE_WORK_OPTIONS'),
    ],

    // The one-off deploy-commands task (`moonrise:deploy-commands`): the commands it runs, as the control plane passed
    // them in the task's overrides: a JSON list of argv lists, run in order without a shell.
    'deploy' => [
        'commands' => env('MOONRISE_DEPLOY_COMMANDS'),
    ],

    'lambda' => [
        // The concrete SQS connection queue Lambdas consume. App code still dispatches through the "moonrise" router.
        'queue_connection' => env('MOONRISE_LAMBDA_QUEUE_CONNECTION', 'sqs'),

        // M5-D4: a job on Lambda gets the invocation's remaining time less this many seconds, whatever its own
        // $timeout, so its failure can be recorded and its message settled before the invocation ends.
        'job_time_margin_seconds' => (int) env('MOONRISE_LAMBDA_JOB_MARGIN_SECONDS', 10),

        // M5-D7: a command on the command function gets SIGTERM this many seconds before the invocation ends, so its
        // exit is always reported.
        'command_margin_seconds' => (int) env('MOONRISE_LAMBDA_COMMAND_MARGIN_SECONDS', 10),

        // Set by Lambda: the function and version a job line names in place of a task ARN.
        'function_name' => env('AWS_LAMBDA_FUNCTION_NAME'),
        'function_version' => env('AWS_LAMBDA_FUNCTION_VERSION'),
    ],

    'ecs' => [
        // Injected by the ECS agent into every task container.
        'agent_uri' => env('ECS_AGENT_URI'),

        // The task metadata endpoint v4, also injected by ECS: where a task learns its own ARN.
        'metadata_uri' => env('ECS_CONTAINER_METADATA_URI_V4'),
    ],

    'aws' => [
        'region' => env('AWS_REGION', env('AWS_DEFAULT_REGION')),
    ],

    // M6-D13: where `moonrise:assets:publish` puts the Vite build (under build/), set on the publish task only.
    'assets' => [
        'bucket' => env('MOONRISE_ASSETS_BUCKET'),
    ],

    // R90: `moonrise:data:load`, which loads a copy of another database (the Laravel Cloud dump) into this one.
    'data' => [
        // Where the downloaded copy is kept while it loads (it is deleted at the end); unset means the system's temp
        // directory.
        'directory' => env('MOONRISE_DATA_DIRECTORY'),

        // A progress line is written at most this often while the copy downloads, is checked and loads.
        'progress_seconds' => (int) env('MOONRISE_DATA_PROGRESS_SECONDS', 5),
    ],

];
