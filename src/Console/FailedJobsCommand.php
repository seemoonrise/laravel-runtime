<?php

// `php artisan moonrise:failed-jobs`, which the Queues page runs inside the environment (M5-D5, M5-D6), on the database-uuids store only:
//   list [--page=N] [--before=ID] --json   50 failures a page, newest first, never a payload or a full exception (FailedJobListing)
//   show <uuid> [--json]                   one failure's masked exception, 16 KB at most, never its payload
//   retry <uuid>... [--to-current-placement] [--json]   1 to 100 uuids, never "all" (FailedJobRetry)
//   forget <uuid>... [--json]              1 to 100 uuids, never "all"
// A refused retry, an unknown uuid or a failed push exits 1; a malformed request exits 2 and changes nothing.

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Moonrise\Runtime\Logging\OutputMask;
use Moonrise\Runtime\Queue\FailedJobListing;
use Moonrise\Runtime\Queue\FailedJobOutcome;
use Moonrise\Runtime\Queue\FailedJobRetry;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use RuntimeException;
use Throwable;

final class FailedJobsCommand extends Command
{
    public const int MAX_UUIDS = 100;

    protected $signature = 'moonrise:failed-jobs
                            {action : list, show, retry or forget}
                            {uuids?* : The failed jobs\' uuids (1 to 100; never "all")}
                            {--page=1 : The page to list, 50 failures each}
                            {--before= : The anchor the first page answered, so later pages never repeat it}
                            {--to-current-placement : Retry a job whose queue has moved to where it is placed now}
                            {--json : Print JSON}';

    protected $description = 'List, show, retry or forget failed jobs by uuid';

    public function handle(): int
    {
        $failer = $this->laravel['queue.failer'];

        if (! $failer instanceof GenerationAwareFailedJobProvider) {
            $this->error('Moonrise: moonrise:failed-jobs reads the database-uuids failed-job store, and this app keeps failures elsewhere (queue.failed.driver).');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'list' => $this->list($failer),
            'show' => $this->show($failer),
            'retry' => $this->eachUuid(fn (string $uuid): FailedJobOutcome => $this->retryOne($failer, $uuid)),
            'forget' => $this->eachUuid(fn (string $uuid): FailedJobOutcome => $this->forgetOne($failer, $uuid)),
            default => $this->refuse('Moonrise: the action is list, show, retry or forget.'),
        };
    }

    private function list(GenerationAwareFailedJobProvider $failer): int
    {
        $page = max(1, (int) $this->option('page'));
        $before = $this->option('before');

        $this->printJson((new FailedJobListing($failer, OutputMask::ofThisProcess()))->page($page, is_numeric($before) ? (int) $before : null));

        return self::SUCCESS;
    }

    private function show(GenerationAwareFailedJobProvider $failer): int
    {
        $uuids = (array) $this->argument('uuids');

        if (count($uuids) !== 1) {
            return $this->refuse('Moonrise: show takes one uuid.');
        }

        $shown = (new FailedJobListing($failer, OutputMask::ofThisProcess()))->exceptionOf((string) $uuids[0]);

        if ($shown === null) {
            $this->error("Moonrise: no failed job has uuid [{$uuids[0]}].");

            return self::FAILURE;
        }

        $this->option('json') ? $this->printJson($shown) : $this->line($shown['exception']);

        return self::SUCCESS;
    }

    /** @param \Closure(string): FailedJobOutcome $act */
    private function eachUuid(\Closure $act): int
    {
        $uuids = array_values(array_map('strval', (array) $this->argument('uuids')));

        if ($uuids === [] || count($uuids) > self::MAX_UUIDS || in_array('all', $uuids, true)) {
            return $this->refuse('Moonrise: name 1 to '.self::MAX_UUIDS.' failed jobs by uuid; there is never a retry or forget of "all".');
        }

        $outcomes = array_map($act, array_values(array_unique($uuids)));
        $this->option('json')
            ? $this->printJson(['results' => array_map(fn (FailedJobOutcome $outcome): array => $outcome->toArray(), $outcomes)])
            : array_map(fn (FailedJobOutcome $outcome) => $this->line(implode(' ', $outcome->toArray())), $outcomes);

        return array_filter($outcomes, fn (FailedJobOutcome $outcome): bool => ! $outcome->succeeded()) === [] ? self::SUCCESS : self::FAILURE;
    }

    private function retryOne(GenerationAwareFailedJobProvider $failer, string $uuid): FailedJobOutcome
    {
        try {
            return $this->laravel->make(FailedJobRetry::class, ['failer' => $failer])->retry($uuid, (bool) $this->option('to-current-placement'));
        } catch (Throwable $failure) {
            report(new RuntimeException("Moonrise: retrying failed job [{$uuid}] failed with ".$failure::class.'; the failure was kept.'));

            return FailedJobOutcome::refused($uuid, 'The push failed ('.$failure::class.'), so the failure was kept.');
        }
    }

    private function forgetOne(GenerationAwareFailedJobProvider $failer, string $uuid): FailedJobOutcome
    {
        return $failer->forget($uuid) ? FailedJobOutcome::forgotten($uuid) : FailedJobOutcome::notFound($uuid);
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::INVALID;
    }

    /** @param array<string, mixed> $value */
    private function printJson(array $value): void
    {
        $this->line(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
