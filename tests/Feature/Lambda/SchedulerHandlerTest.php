<?php

// Feature tests for the scheduler function's handler (M6.5): EventBridge invokes it every minute with a scheduled event, and it runs `php artisan moonrise:schedule:tick --time=<the event's time>` through CommandHandler (so the same masking, streaming and deadline), answering a small result. An event without a valid ISO-8601 time, or from another source, fails the invocation before anything runs. A tick that exits non-zero fails the invocation with its masked output tail. A stand-in artisan in a scratch directory plays the app.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Bref\Context\Context;
use InvalidArgumentException;
use Moonrise\Runtime\Lambda\CommandHandler;
use Moonrise\Runtime\Lambda\SchedulerHandler;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class SchedulerHandlerTest extends TestCase
{
    private const string TIME = '2026-11-14T21:42:00Z';

    private string $directory;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/moonrise-scheduler-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/artisan', <<<'PHP'
            <?php
            file_put_contents(__DIR__.'/argv', json_encode(array_slice($argv, 1))."\n", FILE_APPEND);
            $time = substr($argv[2] ?? '', strlen('--time='));
            if (str_starts_with($time, '2026-11-14T21:43')) { echo 'the token is ', getenv('MOONRISE_TEST_SECRET'), "\n"; fwrite(STDERR, "Failed to dispatch: App\\Jobs\\Nightly\n"); exit(1); }
            if (str_starts_with($time, '2026-11-14T21:44')) { echo str_repeat('x', 6000), "THE-END"; exit(2); }
            if (str_starts_with($time, '2026-11-14T21:45')) { echo str_repeat('€', 5000); exit(4); }
            echo "ticked {$time}\n";
            exit(0);
            PHP);
        $this->stream = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        putenv('MOONRISE_TEST_SECRET');
        unset($_SERVER['MOONRISE_TEST_SECRET']);
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function a_scheduled_event_runs_the_tick_at_the_events_time_and_answers_a_small_result(): void
    {
        $answer = $this->handler()->handle($this->event(self::TIME), $this->context());

        $this->assertSame(['tick' => '2026-11-14T21:42:00Z', 'exit' => 0], $answer);
        $this->assertSame([['moonrise:schedule:tick', '--time=2026-11-14T21:42:00Z']], $this->argvs());
        $this->assertStringContainsString('ticked 2026-11-14T21:42:00Z', $this->log());
    }

    #[Test]
    public function the_command_lines_launch_id_is_the_events_id(): void
    {
        $this->handler()->handle($this->event(self::TIME, ['id' => 'event-abc-123']), $this->context());

        $this->assertStringContainsString('"launch":"event-abc-123"', $this->log());
    }

    #[Test]
    public function without_an_event_id_the_invocations_request_id_names_the_launch(): void
    {
        $this->handler()->handle($this->event(self::TIME), $this->context());

        $this->assertStringContainsString('"launch":"request-1"', $this->log());
    }

    /** @return array<string, array{string, string}> what the event says, what the tick is told */
    public static function validTimes(): array
    {
        return [
            'a UTC time' => ['2026-11-14T21:42:00Z', '2026-11-14T21:42:00Z'],
            'with a zone offset, told in UTC' => ['2026-11-14T16:42:00-05:00', '2026-11-14T21:42:00Z'],
            'with fractional seconds, dropped' => ['2026-11-14T21:42:00.250Z', '2026-11-14T21:42:00Z'],
            'with an offset of zero' => ['2026-11-14T21:42:00+00:00', '2026-11-14T21:42:00Z'],
        ];
    }

    #[Test]
    #[DataProvider('validTimes')]
    public function a_valid_iso_8601_time_is_told_to_the_tick_in_utc(string $time, string $told): void
    {
        $answer = $this->handler()->handle($this->event($time), $this->context());

        $this->assertSame($told, $answer['tick']);
        $this->assertSame([['moonrise:schedule:tick', "--time={$told}"]], $this->argvs());
    }

    /** @return array<string, array{mixed}> */
    public static function badTimes(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'not a string' => [1_763_156_520],
            'words' => ['now'],
            'a date only' => ['2026-11-14'],
            'a time without a zone' => ['2026-11-14T21:42:00'],
            'a month that is not' => ['2026-13-14T21:42:00Z'],
            'a day that is not' => ['2026-02-30T21:42:00Z'],
            'trailing words' => ['2026-11-14T21:42:00Z later'],
            'an option smuggled in' => ['2026-11-14T21:42:00Z --env=production'],
        ];
    }

    #[Test]
    #[DataProvider('badTimes')]
    public function an_event_without_a_valid_time_fails_before_anything_runs(mixed $time): void
    {
        $event = $this->event(self::TIME);
        $time === null ? $event = array_diff_key($event, ['time' => true]) : $event['time'] = $time;

        try {
            $this->handler()->handle($event, $this->context());
            $this->fail('A tick needs the time the event names.');
        } catch (InvalidArgumentException $failure) {
            $this->assertStringContainsString('time', $failure->getMessage());
        }

        $this->assertFileDoesNotExist($this->directory.'/argv');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function otherEvents(): array
    {
        return [
            'another source' => [['source' => 'aws.s3']],
            'no source' => [['source' => null]],
            'a source that only starts alike' => [['source' => 'aws.events.evil']],
            'a manual console test event' => [['source' => 'aws.events', 'detail-type' => 'Something else']],
            'a Moonrise command event' => [['moonrise' => 'command', 'launch' => 'x', 'argv' => ['php', 'artisan', 'touch'], 'source' => null]],
        ];
    }

    /** @param array<string, mixed> $changes */
    #[Test]
    #[DataProvider('otherEvents')]
    public function an_event_that_is_not_a_scheduled_event_from_eventbridge_is_refused(array $changes): void
    {
        $event = array_filter([...$this->event(self::TIME), ...$changes], fn (mixed $value): bool => $value !== null);

        try {
            $this->handler()->handle($event, $this->context());
            $this->fail('Only a scheduled event from EventBridge ticks.');
        } catch (InvalidArgumentException $failure) {
            $this->assertStringContainsString('scheduled event', $failure->getMessage());
        }

        $this->assertFileDoesNotExist($this->directory.'/argv');
    }

    #[Test]
    public function bref_resolves_it_from_the_container_without_a_binding_of_its_own(): void
    {
        $this->assertInstanceOf(SchedulerHandler::class, $this->app->get(SchedulerHandler::class));
    }

    #[Test]
    public function something_that_is_not_an_event_array_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->handle('2026-11-14T21:42:00Z', $this->context());
    }

    #[Test]
    public function a_failing_tick_fails_the_invocation_with_its_exit_code_and_masked_output(): void
    {
        $this->environment(['MOONRISE_TEST_SECRET' => 'supersecret123']);

        try {
            $this->handler()->handle($this->event('2026-11-14T21:43:00Z'), $this->context());
            $this->fail('A failed tick fails the invocation.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('2026-11-14T21:43:00Z', $failure->getMessage());
            $this->assertStringContainsString('exit 1', $failure->getMessage());
            $this->assertStringContainsString('Failed to dispatch: App\Jobs\Nightly', $failure->getMessage());
            $this->assertStringContainsString('[MOONRISE_TEST_SECRET]', $failure->getMessage());
            $this->assertStringNotContainsString('supersecret123', $failure->getMessage().$this->log());
        }
    }

    #[Test]
    public function a_failures_message_keeps_only_the_end_of_a_long_output(): void
    {
        try {
            $this->handler()->handle($this->event('2026-11-14T21:44:00Z'), $this->context());
            $this->fail('A failed tick fails the invocation.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('exit 2', $failure->getMessage());
            $this->assertStringEndsWith('THE-END', $failure->getMessage());
            $this->assertLessThan(5000, strlen($failure->getMessage()));
        }
    }

    #[Test]
    public function a_failures_message_never_holds_a_cut_multibyte_character(): void
    {
        try {
            $this->handler()->handle($this->event('2026-11-14T21:45:00Z'), $this->context());
            $this->fail('A failed tick fails the invocation.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('exit 4', $failure->getMessage());
            $this->assertTrue(mb_check_encoding($failure->getMessage(), 'UTF-8'), 'The message is valid UTF-8 end to end.');
            $this->assertNotFalse(json_encode(['errorMessage' => $failure->getMessage()]), 'It can be put into the error JSON.');
            $this->assertStringEndsWith('€€€', $failure->getMessage());
            $this->assertStringNotContainsString('?', $failure->getMessage());
        }
    }

    /** @param array<string, string> $values set where Symfony Process passes them on: getenv and $_SERVER */
    private function environment(array $values): void
    {
        foreach ($values as $name => $value) {
            putenv("{$name}={$value}");
            $_SERVER[$name] = $value;
        }
    }

    private function handler(): SchedulerHandler
    {
        return new SchedulerHandler(new CommandHandler($this->app['config'], new LogLine($this->stream), $this->directory, $this->stream));
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function event(string $time, array $more = []): array
    {
        return [
            'version' => '0',
            'id' => null,
            'detail-type' => 'Scheduled Event',
            'source' => 'aws.events',
            'time' => $time,
            'detail' => [],
            ...$more,
        ];
    }

    /** @return list<list<string>> */
    private function argvs(): array
    {
        return array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents($this->directory.'/argv')))));
    }

    private function context(): Context
    {
        return new Context('request-1', (int) (microtime(true) * 1000) + 60_000, 'arn:aws:lambda:ca-central-1:424242424242:function:moonrise-control-scheduler', 'trace-1');
    }

    private function log(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }
}
