<?php

// The scheduler function's handler (M6.5), on Bref's function runtime. An EventBridge rule invokes it once a minute with a scheduled event:
//   {"source":"aws.events","detail-type":"Scheduled Event","time":"2026-11-14T21:42:00Z","id":"<uuid>",...}
// It runs `php artisan moonrise:schedule:tick --time=<the event's time, in UTC>` through CommandHandler, so the command runs without a shell, in the app's directory, with the same masking, log lines (command-started and command-finished, the launch being the event's id, or the invocation's request id without one) and deadline. The tick itself decides what a late or repeated delivery means (it takes a lock keyed by the minute and skips an event that is too old); this only passes the event's time on.
// An event that is not a scheduled event from EventBridge, or whose time is not a full ISO-8601 time with a zone, fails the invocation before anything runs. A tick that exits non-zero fails the invocation too, with its exit code and the last 4 KB of its (already masked) output, cut on a character boundary, so Lambda's error metric and the rule's failure alarm see it. A tick that succeeds answers {tick, exit: 0}; its output is in the log.

namespace Moonrise\Runtime\Lambda;

use Bref\Context\Context;
use Bref\Event\Handler;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class SchedulerHandler implements Handler
{
    private const string SOURCE = 'aws.events';

    private const string DETAIL_TYPE = 'Scheduled Event';

    private const int FAILURE_TAIL_BYTES = 4096;

    private const string TIME_PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    public function __construct(private readonly CommandHandler $commands) {}

    /** @return array{tick: string, exit: int} */
    public function handle(mixed $event, Context $context): array
    {
        $event = self::scheduledEvent($event);
        $time = self::timeOf($event);
        $launch = is_string($event['id'] ?? null) && $event['id'] !== '' ? $event['id'] : $context->getAwsRequestId();

        $answer = $this->commands->handle(
            ['moonrise' => 'command', 'launch' => $launch, 'argv' => ['php', 'artisan', 'moonrise:schedule:tick', "--time={$time}"]],
            $context,
        );

        if ($answer['exit'] !== 0) {
            throw new RuntimeException("Moonrise: the scheduler tick for {$time} failed (exit {$answer['exit']}): ".self::tail($answer['output']));
        }

        return ['tick' => $time, 'exit' => 0];
    }

    /** @return array<string, mixed> */
    private static function scheduledEvent(mixed $event): array
    {
        $isScheduled = is_array($event) && ($event['source'] ?? null) === self::SOURCE && ($event['detail-type'] ?? null) === self::DETAIL_TYPE;

        return $isScheduled ? $event : throw new InvalidArgumentException('Moonrise: the scheduler function answers a scheduled event from EventBridge ({"source":"aws.events","detail-type":"Scheduled Event",...}) only.');
    }

    /** The event's time in UTC, as "2026-11-14T21:42:00Z". */
    private static function timeOf(array $event): string
    {
        $time = $event['time'] ?? null;

        if (! is_string($time) || preg_match(self::TIME_PATTERN, $time, $parts) !== 1) {
            throw new InvalidArgumentException('Moonrise: the scheduled event has no valid ISO-8601 time (like 2026-11-14T21:42:00Z) to tick at.');
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $parts[1].$parts[2]);
        $problems = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0))) {
            throw new InvalidArgumentException('Moonrise: the scheduled event has no valid ISO-8601 time (like 2026-11-14T21:42:00Z) to tick at.');
        }

        return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** The last 4 KB or a little more, starting on a character boundary, and valid UTF-8 whatever the command wrote, so the error JSON can always hold it. */
    private static function tail(string $output): string
    {
        $tail = strlen($output) > self::FAILURE_TAIL_BYTES ? mb_strcut($output, strlen($output) - self::FAILURE_TAIL_BYTES) : $output;

        return mb_scrub($tail);
    }
}
