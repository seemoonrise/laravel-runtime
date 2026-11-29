<?php

// Where one named queue really lives: a concrete connection, and the physical queue name on it
// (for example the SQS queue "moonrise-m0-lambda-jobs" behind the app's "lambda-jobs").

namespace Moonrise\Runtime\Queue;

final readonly class Placement
{
    public function __construct(
        public string $connection,
        public string $queue,
    ) {}
}
