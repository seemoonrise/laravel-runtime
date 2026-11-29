<?php

// `php artisan moonrise:drain` runs beside the queue worker (Horizon or queue:work) in every worker task. It ticks the
// DrainCoordinator until the task's release is retired and the worker has finished, then exits 0 so ECS can stop the
// task. The task asked to stop (ECS's SIGTERM, recorded by the entrypoint's trap, or a SIGTERM or SIGINT to this loop
// itself, StopRequest) exits 0 too, once the workers have finished. If the worker dies on its own while serving, with
// no stop asked for, it exits 1 so the container (and the task) is replaced. A failing tick is reported and retried:
// if this loop died, a consumer waiting for protection would wait forever. It ticks every want_tick_seconds (1 s)
// while a consumer waits for protection or the task is stopping, else every tick_seconds (15 s).
// `--once` only checks whether this release was already replaced, before the entrypoint starts the worker.

namespace Moonrise\Runtime\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Sleep;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\DrainState;
use Moonrise\Runtime\Drain\StopRequest;
use Throwable;

final class DrainCommand extends Command
{
    /** `--once` on a release that a newer one has already replaced: the worker must not be started at all. */
    public const int EXIT_RELEASE_RETIRED = 3;

    protected $signature = 'moonrise:drain {--once : Only check whether this release was already replaced, then exit}';

    protected $description = 'Keep this worker task protected while its consumers work, and drain it once its release retires';

    private ?DrainState $lastState = null;

    public function handle(DrainCoordinator $coordinator, Config $config, StopRequest $stop): int
    {
        if ($this->option('once')) {
            return $this->preflight($coordinator);
        }

        $this->recordStopSignals($stop);

        while (true) {
            $state = $this->attempt(fn () => $coordinator->tick(CarbonImmutable::now()));

            $this->reportAnUnreleasedProtection($coordinator);

            if ($state === DrainState::WorkersExited) {
                return self::FAILURE;
            }

            if ($state === DrainState::Stopped) {
                return self::SUCCESS;
            }

            if ($state === DrainState::Retired) {
                return self::SUCCESS;
            }

            $this->sleepUntilNextTick($coordinator, $config);
        }
    }

    /**
     * Up to tick_seconds, in want_tick_seconds slices, waking early once a consumer wants protection, a stop is asked
     * for or the workers are gone, so none of them waits out a whole tick.
     */
    private function sleepUntilNextTick(DrainCoordinator $coordinator, Config $config): void
    {
        $slice = max(1, (int) $config->get('moonrise.drain.want_tick_seconds'));
        $total = $coordinator->shouldTickSoon() ? $slice : max($slice, (int) $config->get('moonrise.drain.tick_seconds'));

        for ($slept = 0; $slept < $total; $slept += $slice) {
            Sleep::for(min($slice, $total - $slept))->seconds();

            if ($coordinator->shouldTickSoon()) {
                return;
            }
        }
    }

    /** A protection call that failed as the task stops or ends never holds it up, but is reported once. */
    private function reportAnUnreleasedProtection(DrainCoordinator $coordinator): void
    {
        $failure = $coordinator->takeUnreleasedProtection();

        if ($failure !== null) {
            report($failure);
        }
    }

    /** A SIGTERM or SIGINT to this loop itself is a stop asked for (StopRequest), and the loop carries on to see it through. */
    private function recordStopSignals(StopRequest $stop): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        $this->trap([SIGTERM, SIGINT], fn () => $stop->request());
    }

    /**
     * Exit codes for the entrypoint: 0 serving, 1 the check failed (retried), EXIT_RELEASE_RETIRED a newer release is
     * already live (don't start the worker).
     */
    private function preflight(DrainCoordinator $coordinator): int
    {
        $state = $this->attempt(fn () => $coordinator->preflight(CarbonImmutable::now()));

        return match ($state) {
            null => self::FAILURE,
            DrainState::Retired => self::EXIT_RELEASE_RETIRED,
            default => self::SUCCESS,
        };
    }

    /** @param callable(): DrainState $tick */
    private function attempt(callable $tick): ?DrainState
    {
        try {
            $state = $tick();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $this->announceChange($state);

        return $state;
    }

    private function announceChange(DrainState $state): void
    {
        if ($state === $this->lastState) {
            return;
        }

        $this->lastState = $state;
        $this->info("Moonrise drain: {$state->value}");
    }
}
