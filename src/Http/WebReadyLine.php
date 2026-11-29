<?php

// M8's web-ready line: the first successful health check of each web task logs, once,
//   {"moonrise":"web-ready","task":"arn:aws:ecs:...","release":42,"at":"2026-10-24T09:15:02.345Z"}
// for the wake timeline (M8-D12: "the task's first healthy /up"). A health check is the request that dispatched
// DiagnosingHealth; it counts once its response is a success, and `at` is the moment that response was ready. The
// process that creates the lock file under the state path at that moment is the only one that writes the line, after
// its response is sent (the task's ARN may need the metadata endpoint); the task's other processes and later
// requests never do.

namespace Moonrise\Runtime\Http;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Logging\LogLine;

final class WebReadyLine
{
    public const string LOCK_FILE = 'web-ready';

    private bool $diagnosing = false;

    private ?CarbonImmutable $healthyAt = null;

    public function __construct(
        private readonly LogLine $log,
        private readonly TaskIdentity $task,
        private readonly ?int $release,
        private readonly string $statePath,
    ) {}

    /** DiagnosingHealth: this request is a health check. */
    public function diagnosing(): void
    {
        $this->diagnosing = true;
    }

    /**
     * The lock is claimed here, as the response is ready: a process that answered first can reach its terminating
     * callbacks after a later one (terminable middleware runs before them), and the line must name the first.
     */
    public function handled(RequestHandled $event): void
    {
        $isFirstHealthyCheck = $this->diagnosing && $event->response->isSuccessful() && ! $this->alreadyLogged() && $this->claimTheLine();
        $this->diagnosing = false;

        if ($isFirstHealthyCheck) {
            $this->healthyAt = CarbonImmutable::now('UTC');
        }
    }

    /** After the response was sent, in the process that claimed the line only. */
    public function terminating(): void
    {
        $healthyAt = $this->healthyAt;
        $this->healthyAt = null;

        if ($healthyAt === null) {
            return;
        }

        $this->log->write('web-ready', ['task' => $this->task->taskArn(), 'release' => $this->release, 'at' => $healthyAt->format('Y-m-d\TH:i:s.v\Z')]);
    }

    private function alreadyLogged(): bool
    {
        return is_file($this->lockFile());
    }

    /** Creating the lock file is atomic: of every process in the task, only the first to create it writes the line. */
    private function claimTheLine(): bool
    {
        if (! is_dir($this->statePath)) {
            @mkdir($this->statePath, 0775, true);
        }

        $lock = @fopen($this->lockFile(), 'x');

        if ($lock === false) {
            return false;
        }

        fclose($lock);

        return true;
    }

    private function lockFile(): string
    {
        return rtrim($this->statePath, '/').'/'.self::LOCK_FILE;
    }
}
