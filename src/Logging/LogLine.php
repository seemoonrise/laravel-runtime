<?php

// Writes one JSON object per line, {"moonrise": "<event>", ...}, to stderr (which ECS ships to CloudWatch Logs),
// for the lines the control plane searches for: worker-ready, job-attempt-started, job-attempt-finished, web-ready.
// Callers pass only names, ids and numbers (a field may be a list or map of them, as moonrise:data:load's per-table
// counts are): never a payload or a value from the environment.

namespace Moonrise\Runtime\Logging;

final readonly class LogLine
{
    /** @var resource */
    private mixed $stream;

    /** @param resource|null $stream stderr by default; a web process has no STDERR constant, so it is opened by name */
    public function __construct(mixed $stream = null)
    {
        $this->stream = $stream ?? (defined('STDERR') ? STDERR : fopen('php://stderr', 'wb'));
    }

    /** @param array<string, scalar|array<array-key, mixed>|null> $fields */
    public function write(string $event, array $fields): void
    {
        fwrite($this->stream, json_encode(['moonrise' => $event, ...$fields], JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
}
