<?php

// Laravel's own `queue:retry`, while the generation-aware store is the bound queue.failer (M5-D6). It is Laravel's RetryCommand with two seams only:
//   - refreshRetryUntil(), which Laravel applies to every payload it pushes, also gives the payload a newer generation (and notes the generation it retried);
//   - handle() runs Laravel's own handle() inside the store's whileRetrying(), so the forget Laravel calls after each push deletes the row only while it still holds the generation that was retried.
// So a retry that fails again before the forget keeps its own failure. Ids, "all", --queue, --range, JobRetryRequested and the messages are Laravel's.

namespace Moonrise\Runtime\Console;

use Illuminate\Queue\Console\RetryCommand as LaravelRetryCommand;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;

class RetryCommand extends LaravelRetryCommand
{
    public function handle()
    {
        $failer = $this->laravel['queue.failer'];

        return $failer instanceof GenerationAwareFailedJobProvider
            ? $failer->whileRetrying(fn () => parent::handle())
            : parent::handle();
    }

    protected function refreshRetryUntil($payload)
    {
        $payload = parent::refreshRetryUntil($payload);
        $failer = $this->laravel['queue.failer'];

        return $failer instanceof GenerationAwareFailedJobProvider ? $failer->stampRetry($payload) : $payload;
    }
}
