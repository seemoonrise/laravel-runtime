<?php

// The `queue:work` arguments for a queue-work worker task (M3-D16), from what the compiler writes:
//   MOONRISE_WORKER_QUEUES       connection:queue pairs in priority order (AppEnvironment), one connection only
//   MOONRISE_WORKER_TIMEOUT      seconds, the workload's timeout
//   MOONRISE_QUEUE_WORK_OPTIONS  JSON {"sleep": int>=0, "tries": int>=0, "backoff": int>=0 or [int>=0, ...],
//                                "memory": int>=1 (MB)}; every key optional, no others
// The worker always runs as --name=moonrise: the name its pop callback is registered under.

namespace Moonrise\Runtime\Queue;

use InvalidArgumentException;
use stdClass;

final readonly class QueueWorkOptions
{
    public const string WORKER_NAME = 'moonrise';

    /** queue:work's own --memory default. */
    private const int DEFAULT_MEMORY_MEGABYTES = 128;

    private const string QUEUES = 'MOONRISE_WORKER_QUEUES';

    private const string TIMEOUT = 'MOONRISE_WORKER_TIMEOUT';

    private const string OPTIONS = 'MOONRISE_QUEUE_WORK_OPTIONS';

    /** Option => its smallest allowed value, in the order they are passed. */
    private const array MINIMUMS = ['sleep' => 0, 'tries' => 0, 'backoff' => 0, 'memory' => 1];

    /**
     * @param  list<string>  $queues
     * @param  array<string, int|list<int>>  $options
     */
    private function __construct(
        public string $connection,
        public array $queues,
        public ?int $timeout,
        public array $options,
    ) {}

    public static function fromSettings(string $workerQueues, ?string $timeout, ?string $options): self
    {
        [$connection, $queues] = self::parseQueues($workerQueues);

        return new self($connection, $queues, self::parseTimeout($timeout), self::parseOptions($options));
    }

    /** The `--memory` restart threshold in MB: the option when given, otherwise queue:work's own default. */
    public function memoryThresholdMegabytes(): int
    {
        return $this->options['memory'] ?? self::DEFAULT_MEMORY_MEGABYTES;
    }

    /** @return list<string> */
    public function arguments(): array
    {
        $arguments = [$this->connection, '--name='.self::WORKER_NAME, '--queue='.implode(',', $this->queues)];

        if ($this->timeout !== null) {
            $arguments[] = "--timeout={$this->timeout}";
        }

        foreach ($this->options as $name => $value) {
            $arguments[] = "--{$name}=".implode(',', (array) $value);
        }

        return $arguments;
    }

    /** @return array{0: string, 1: list<string>} */
    private static function parseQueues(string $workerQueues): array
    {
        $connections = [];
        $queues = [];

        foreach (explode(',', $workerQueues) as $pair) {
            [$connection, $queue] = array_pad(explode(':', $pair, 2), 2, '');

            if ($connection === '' || $queue === '') {
                throw new InvalidArgumentException('Moonrise: '.self::QUEUES.' must list connection:queue pairs, separated by commas.');
            }

            $connections[$connection] = true;
            $queues[] = $queue;
        }

        if (count($connections) > 1) {
            throw new InvalidArgumentException('Moonrise: a queue-work worker consumes one connection, but '.self::QUEUES.' names '.implode(', ', array_keys($connections)).'.');
        }

        return [array_key_first($connections), $queues];
    }

    private static function parseTimeout(?string $timeout): ?int
    {
        if ($timeout === null || $timeout === '') {
            return null;
        }

        if (ctype_digit($timeout) && (int) $timeout > 0) {
            return (int) $timeout;
        }

        throw new InvalidArgumentException('Moonrise: '.self::TIMEOUT.' must be a positive number of seconds.');
    }

    /**
     * MOONRISE_QUEUE_WORK_OPTIONS alone, typed (the queue Lambda reads tries and backoff from it).
     *
     * @return array<string, int|list<int>>
     */
    public static function parseOptions(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        $decoded = json_decode($json, false);

        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException('Moonrise: '.self::OPTIONS.' must be a JSON object.');
        }

        return self::typedOptions((array) $decoded);
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, int|list<int>>
     */
    private static function typedOptions(array $given): array
    {
        $unknown = array_diff(array_keys($given), array_keys(self::MINIMUMS));

        if ($unknown !== []) {
            throw new InvalidArgumentException('Moonrise: '.self::OPTIONS.' has unknown option(s): '.implode(', ', $unknown).'.');
        }

        $typed = [];

        foreach (self::MINIMUMS as $name => $minimum) {
            if (array_key_exists($name, $given)) {
                $typed[$name] = self::typedOption($name, $given[$name], $minimum);
            }
        }

        return $typed;
    }

    /** @return int|list<int> */
    private static function typedOption(string $name, mixed $value, int $minimum): int|array
    {
        $values = $name === 'backoff' && is_array($value) ? $value : [$value];
        $invalid = array_filter($values, fn (mixed $each) => ! is_int($each) || $each < $minimum);
        $valid = $values !== [] && array_is_list($values) && $invalid === [];

        if (! $valid) {
            throw new InvalidArgumentException('Moonrise: '.self::OPTIONS." has an invalid {$name}: a whole number of at least {$minimum}".($name === 'backoff' ? ', or a list of them' : '').'.');
        }

        return is_array($value) ? $values : $value;
    }
}
