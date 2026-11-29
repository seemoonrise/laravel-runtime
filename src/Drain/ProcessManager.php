<?php

// Which queue worker a worker task runs (MOONRISE_PROCESS_MANAGER), and the command line that starts it:
//   horizon     php artisan horizon (the app's own Horizon configuration; one Horizon per environment, M3-D17)
//   queue-work  php artisan queue:work <connection> --name=moonrise ... (one process per task, M3-D16)

namespace Moonrise\Runtime\Drain;

use InvalidArgumentException;
use Moonrise\Runtime\Process\MemoryLimit;
use Moonrise\Runtime\Queue\QueueWorkOptions;

enum ProcessManager: string
{
    case Horizon = 'horizon';
    case QueueWork = 'queue-work';

    public static function fromSetting(?string $setting): self
    {
        if ($setting === null || $setting === '') {
            return self::Horizon;
        }

        return self::tryFrom($setting) ?? throw new InvalidArgumentException(
            "Moonrise: MOONRISE_PROCESS_MANAGER must be horizon or queue-work, not [{$setting}]."
        );
    }

    /**
     * Horizon is left as it is (it has its own per-supervisor memory settings and the app's configuration); queue:work
     * gets `-d memory_limit` above its --memory threshold when PHP's current limit ($currentMemoryLimit, default the
     * running one) is lower (MemoryLimit).
     *
     * @return list<string>
     */
    public function commandLine(string $php, string $artisan, ?QueueWorkOptions $options, ?string $currentMemoryLimit = null): array
    {
        return match ($this) {
            self::Horizon => [$php, $artisan, 'horizon'],
            self::QueueWork => $this->queueWorkCommandLine($php, $artisan, $options, $currentMemoryLimit ?? (string) ini_get('memory_limit')),
        };
    }

    /** @return list<string> */
    private function queueWorkCommandLine(string $php, string $artisan, ?QueueWorkOptions $options, string $currentMemoryLimit): array
    {
        $options ?? throw new InvalidArgumentException('Moonrise: a queue-work worker needs MOONRISE_WORKER_QUEUES.');

        return [
            $php,
            ...MemoryLimit::flags($options->memoryThresholdMegabytes(), $currentMemoryLimit),
            $artisan,
            'queue:work',
            ...$options->arguments(),
        ];
    }
}
