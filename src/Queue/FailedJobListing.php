<?php

// What `moonrise:failed-jobs` shows of the database-uuids store (M5-D5): pages of 50 failures, newest first, anchored at an id ("before") so a later page never repeats an earlier one while new failures arrive; each one's uuid, place, logical queue, job, time, exception class and a one-line excerpt (300 characters at most, environment values masked), never its payload or its full exception; and one failure's masked exception, 16 KB at most.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Logging\OutputMask;

final readonly class FailedJobListing
{
    public const int PER_PAGE = 50;

    private const int EXCERPT_CHARACTERS = 300;

    private const int EXCEPTION_BYTES = 16 * 1024;

    public function __construct(
        private GenerationAwareFailedJobProvider $failer,
        private OutputMask $mask,
    ) {}

    /**
     * @return array{failures: list<array<string, mixed>>, page: int, before: int, more: bool}
     */
    public function page(int $page, ?int $before): array
    {
        $before ??= (int) $this->failer->getTable()->max('id');
        $rows = $this->failer->getTable()
            ->where('id', '<=', $before)
            ->orderByDesc('id')
            ->offset(($page - 1) * self::PER_PAGE)
            ->limit(self::PER_PAGE + 1)
            ->get(['uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at']);

        return [
            'failures' => $rows->take(self::PER_PAGE)->map($this->entry(...))->values()->all(),
            'page' => $page,
            'before' => $before,
            'more' => $rows->count() > self::PER_PAGE,
        ];
    }

    /** @return array{uuid: string, exception: string, truncated: bool}|null */
    public function exceptionOf(string $uuid): ?array
    {
        $exception = $this->failer->getTable()->where('uuid', $uuid)->value('exception');

        if ($exception === null) {
            return null;
        }

        $masked = $this->mask->apply((string) $exception);

        return ['uuid' => $uuid, 'exception' => mb_strcut($masked, 0, self::EXCEPTION_BYTES), 'truncated' => strlen($masked) > self::EXCEPTION_BYTES];
    }

    /** @return array<string, mixed> */
    private function entry(object $row): array
    {
        $payload = (array) json_decode((string) $row->payload, true);
        $class = self::exceptionClass(strtok((string) $row->exception, "\n") ?: '');
        $firstLine = strtok($this->mask->apply((string) $row->exception), "\n") ?: '';

        return [
            'uuid' => (string) $row->uuid,
            'connection' => (string) $row->connection,
            'queue' => (string) $row->queue,
            'logicalQueue' => is_string($payload[LogicalQueueStamp::KEY] ?? null) ? $payload[LogicalQueueStamp::KEY] : null,
            'job' => is_string($payload['displayName'] ?? null) ? $payload['displayName'] : null,
            'failedAt' => CarbonImmutable::parse((string) $row->failed_at)->toIso8601String(),
            'exceptionClass' => $class,
            'excerpt' => mb_substr($firstLine, 0, self::EXCERPT_CHARACTERS),
            'deadLettered' => $class === DeadLettered::class,
        ];
    }

    /** "App\Failure: message in file:line" or "App\Failure in file:line": the class. */
    private static function exceptionClass(string $firstLine): ?string
    {
        return preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?::| in )/', $firstLine, $match) === 1 ? $match[1] : null;
    }
}
