<?php

// The command function's handler (M5-D7), on Bref's function runtime. Two events:
//   {"moonrise":"ping"}: the warm-up (M5-D9). It answers {release, configSha256}, what this version loaded, and runs nothing.
//   {"moonrise":"command","launch":"<ULID>","argv":["php","artisan",...]}: runs the command without a shell, in the app's directory, with this process's environment. A command-started and a command-finished line name the launch, and the output streams to the log as it comes. The answer is {launch, exit, output, truncated}: the exit code and at most the last 256 KB of output.
// Only `php artisan <something>` runs: argv must be a list of strings that starts so (a string, a shell, or php alone is refused). Every environment value of 6 or more characters is masked in the started line (argument by argument, before quoting) and in the streamed output and the answer (each stream on its own, holding back only what could still be the start of a value, so a value cut by a chunk, a newline or the other stream is masked whole). A command still running 10 s before the invocation ends (moonrise.lambda.command_margin_seconds) gets SIGTERM, then SIGKILL 5 s later, and the answer is exit 143, so the result is always told before Lambda stops the invocation.

namespace Moonrise\Runtime\Lambda;

use Bref\Context\Context;
use Bref\Event\Handler;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use Moonrise\Runtime\Deploy\DeployCommandList;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Logging\OutputMask;
use Symfony\Component\Process\Process;

final class CommandHandler implements Handler
{
    public const int OUTPUT_TAIL_BYTES = 262_144;

    public const int EXIT_TERMINATED = 143;

    private const int KILL_AFTER_SECONDS = 5;

    private const int POLL_MICROSECONDS = 50_000;

    /**
     * @param  resource  $output  where the command's output streams (stderr, which Lambda ships to CloudWatch Logs)
     */
    public function __construct(
        private readonly Config $config,
        private readonly LogLine $log,
        private readonly string $basePath,
        private readonly mixed $output = STDERR,
    ) {}

    /** @return array<string, mixed> */
    public function handle(mixed $event, Context $context): array
    {
        return match (self::kindOf($event)) {
            'ping' => $this->ping(),
            default => $this->run(self::launchOf($event), self::argvOf($event), $context),
        };
    }

    /** @return array{release: mixed, configSha256: mixed} */
    private function ping(): array
    {
        return ['release' => $this->config->get('moonrise.release'), 'configSha256' => $this->config->get('moonrise.config.sha256')];
    }

    /**
     * @param  non-empty-list<string>  $argv
     * @return array{launch: string, exit: int, output: string, truncated: bool}
     */
    private function run(string $launch, array $argv, Context $context): array
    {
        $startedAt = microtime(true);
        $stopAt = $startedAt + $context->getRemainingTimeInMillis() / 1000 - (int) $this->config->get('moonrise.lambda.command_margin_seconds', 10);
        $mask = OutputMask::ofThisProcess();
        $tail = new OutputTail(self::OUTPUT_TAIL_BYTES);
        $emit = function (string $masked) use ($tail): void {
            $tail->append($masked);
            fwrite($this->output, $masked);
        };
        $streams = [Process::OUT => new StreamMasker($mask, $emit), Process::ERR => new StreamMasker($mask, $emit)];

        $this->log->write('command-started', ['launch' => $launch, 'command' => DeployCommandList::display(array_map($mask->apply(...), $argv))]);
        $process = new Process([PHP_BINARY, ...array_slice($argv, 1)], $this->basePath, null, null, null);
        $process->start(fn (string $type, string $chunk) => $streams[$type]->append($chunk));
        $exit = $this->waitFor($process, $stopAt);
        array_map(fn (StreamMasker $stream) => $stream->flush(), $streams);
        $this->log->write('command-finished', ['launch' => $launch, 'exit' => $exit, 'seconds' => round(microtime(true) - $startedAt, 3)]);

        return ['launch' => $launch, 'exit' => $exit, 'output' => $tail->text(), 'truncated' => $tail->truncated()];
    }

    /** The command's exit code, or 143 once it had to be stopped for the deadline. */
    private function waitFor(Process $process, float $stopAt): int
    {
        $terminatedAt = null;

        while ($process->isRunning()) {
            if ($terminatedAt === null && microtime(true) >= $stopAt) {
                $process->signal(SIGTERM);
                $terminatedAt = microtime(true);
            } elseif ($terminatedAt !== null && microtime(true) >= $terminatedAt + self::KILL_AFTER_SECONDS) {
                $process->signal(SIGKILL);
            }

            usleep(self::POLL_MICROSECONDS);
        }

        return $terminatedAt !== null ? self::EXIT_TERMINATED : ($process->getExitCode() ?? 1);
    }

    private static function kindOf(mixed $event): string
    {
        $kind = is_array($event) ? ($event['moonrise'] ?? null) : null;

        return in_array($kind, ['ping', 'command'], true)
            ? $kind
            : throw new InvalidArgumentException('Moonrise: the command function answers {"moonrise":"ping"} and {"moonrise":"command",...} only.');
    }

    /** @param array<string, mixed> $event */
    private static function launchOf(array $event): string
    {
        $launch = $event['launch'] ?? null;

        return is_string($launch) && $launch !== '' ? $launch : throw new InvalidArgumentException('Moonrise: a command needs its launch id.');
    }

    /**
     * @param  array<string, mixed>  $event
     * @return non-empty-list<string>
     */
    private static function argvOf(array $event): array
    {
        $argv = $event['argv'] ?? null;

        return DeployCommandList::isArtisan($argv) ? $argv : throw new InvalidArgumentException('Moonrise: a command is a list of strings starting with "php", "artisan" and the command to run; nothing else runs.');
    }
}
