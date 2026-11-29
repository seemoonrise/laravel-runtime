<?php

// Feature tests for the command function's handler (M5-D7, M5-D9): {"moonrise":"ping"} answers the release and config it loaded without running anything (the warm-up); {"moonrise":"command","launch":...,"argv":[...]} runs `php artisan ...` without a shell, between command-started and command-finished lines naming the launch, and answers the exit code with at most the last 256 KB of output. Anything that is not `php artisan` is refused. A command still running 10 s before the invocation ends gets SIGTERM, and the answer is exit 143. A stand-in artisan in a scratch directory plays the app.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Bref\Context\Context;
use InvalidArgumentException;
use Moonrise\Runtime\Lambda\CommandHandler;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class CommandHandlerTest extends TestCase
{
    private const string LAUNCH = '01JLAUNCH0000000000000000';

    private string $directory;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/moonrise-command-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/artisan', <<<'PHP'
            <?php
            $command = $argv[1] ?? '';
            if ($command === 'migrate:status') { echo "Migration status: all ran\n"; exit(0); }
            if ($command === 'big') { echo str_repeat('x', 300 * 1024), "THE-END"; exit(0); }
            if ($command === 'fail') { fwrite(STDERR, "it failed\n"); exit(3); }
            if ($command === 'hang') { sleep(30); exit(0); }
            if ($command === 'touch') { touch(__DIR__.'/ran'); exit(0); }
            if ($command === 'echo-pem') { echo 'key: ', getenv('MOONRISE_TEST_PEM'), "\n"; exit(0); }
            if ($command === 'split-secret') { $s = getenv('MOONRISE_TEST_SECRET'); echo substr($s, 0, 5); fflush(STDOUT); usleep(150000); fwrite(STDERR, "noise\n"); fflush(STDERR); usleep(150000); echo substr($s, 5), "\n"; exit(0); }
            if ($command === 'echo-secret') { echo 'the token is ', getenv('MOONRISE_TEST_SECRET'), "\n"; fwrite(STDERR, 'and again '.getenv('MOONRISE_TEST_SECRET')."\n"); exit(0); }
            exit(9);
            PHP);
        $this->stream = fopen('php://memory', 'w+');
        config()->set('moonrise.release', '42');
        config()->set('moonrise.config.sha256', str_repeat('a', 64));
    }

    protected function tearDown(): void
    {
        putenv('MOONRISE_TEST_SECRET');
        putenv('MOONRISE_TEST_PEM');
        unset($_SERVER['MOONRISE_TEST_SECRET'], $_SERVER['MOONRISE_TEST_PEM']);
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function a_ping_answers_the_release_and_config_and_runs_nothing(): void
    {
        $answer = $this->handler()->handle(['moonrise' => 'ping'], $this->context(60_000));

        $this->assertSame(['release' => '42', 'configSha256' => str_repeat('a', 64)], $answer);
        $this->assertFileDoesNotExist($this->directory.'/ran');
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function an_artisan_command_runs_between_its_markers(): void
    {
        $answer = $this->handler()->handle($this->command(['php', 'artisan', 'migrate:status']), $this->context(60_000));

        $this->assertSame(0, $answer['exit']);
        $this->assertStringContainsString('Migration status: all ran', $answer['output']);
        $this->assertSame(self::LAUNCH, $answer['launch']);
        $lines = array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode(PHP_EOL, $this->log()), fn (string $line): bool => str_starts_with($line, '{"moonrise"'))));
        $this->assertSame(['command-started', 'command-finished'], array_column($lines, 'moonrise'));
        $this->assertSame([self::LAUNCH, self::LAUNCH], array_column($lines, 'launch'));
        $this->assertSame(0, $lines[1]['exit']);
    }

    #[Test]
    public function environment_values_are_masked_in_its_line_its_streamed_output_and_its_answer(): void
    {
        putenv('MOONRISE_TEST_SECRET=supersecret123');
        $_SERVER['MOONRISE_TEST_SECRET'] = 'supersecret123';

        $answer = $this->handler()->handle($this->command(['php', 'artisan', 'echo-secret', '--token=supersecret123']), $this->context(60_000));

        $this->assertStringNotContainsString('supersecret123', $answer['output']);
        $this->assertStringContainsString('[MOONRISE_TEST_SECRET]', $answer['output']);
        $this->assertStringNotContainsString('supersecret123', $this->log(), 'Neither the started line nor the streamed output holds it.');
    }

    #[Test]
    public function a_value_spanning_lines_or_split_by_the_other_stream_is_masked_whole(): void
    {
        $this->environment(['MOONRISE_TEST_PEM' => "-----BEGIN KEY-----\nmiddle-line-of-the-key\n-----END KEY-----", 'MOONRISE_TEST_SECRET' => 'supersecret123']);

        $pem = $this->handler()->handle($this->command(['php', 'artisan', 'echo-pem']), $this->context(60_000));
        $split = $this->handler()->handle($this->command(['php', 'artisan', 'split-secret']), $this->context(60_000));

        $this->assertStringNotContainsString('middle-line-of-the-key', $pem['output'].$this->log());
        $this->assertStringContainsString('[MOONRISE_TEST_PEM]', $pem['output']);
        $this->assertStringNotContainsString('secret123', $split['output'].$this->log());
        $this->assertStringContainsString('[MOONRISE_TEST_SECRET]', $split['output']);
    }

    #[Test]
    public function a_value_with_a_quote_in_an_argument_is_masked_in_the_started_line(): void
    {
        $this->environment(['MOONRISE_TEST_SECRET' => "secret'with-quote"]);

        $this->handler()->handle($this->command(['php', 'artisan', 'migrate:status', "--token=secret'with-quote"]), $this->context(60_000));

        $this->assertStringNotContainsString('with-quote', $this->log());
    }

    #[Test]
    public function a_failing_command_answers_its_exit_code(): void
    {
        $answer = $this->handler()->handle($this->command(['php', 'artisan', 'fail']), $this->context(60_000));

        $this->assertSame(3, $answer['exit']);
        $this->assertStringContainsString('it failed', $answer['output']);
    }

    /** @return array<string, array{mixed}> */
    public static function notArtisan(): array
    {
        return [
            'a shell' => [['sh', '-c', 'touch ran']],
            'php without artisan' => [['php', '-r', 'touch("ran");']],
            'artisan with nothing to run' => [['php', 'artisan']],
            'a string' => ['php artisan touch'],
            'an argument that is not a string' => [['php', 'artisan', 5]],
        ];
    }

    #[Test]
    #[DataProvider('notArtisan')]
    public function anything_but_php_artisan_is_refused(mixed $argv): void
    {
        try {
            $this->handler()->handle(['moonrise' => 'command', 'launch' => self::LAUNCH, 'argv' => $argv], $this->context(60_000));
            $this->fail('Only php artisan runs.');
        } catch (InvalidArgumentException) {
        }

        $this->assertFileDoesNotExist($this->directory.'/ran');
    }

    #[Test]
    public function only_the_last_256_kb_of_output_is_answered(): void
    {
        $answer = $this->handler()->handle($this->command(['php', 'artisan', 'big']), $this->context(60_000));

        $this->assertSame(256 * 1024, strlen($answer['output']));
        $this->assertStringEndsWith('THE-END', $answer['output']);
        $this->assertTrue($answer['truncated']);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function a_command_still_running_near_the_end_of_the_invocation_gets_sigterm_and_answers_143(): void
    {
        $started = microtime(true);

        $answer = $this->handler()->handle($this->command(['php', 'artisan', 'hang']), $this->context(11_500));

        $this->assertSame(143, $answer['exit']);
        $this->assertLessThan(5.0, microtime(true) - $started, 'Stopped 10 s before the invocation ends, not after 30 s.');
    }

    #[Test]
    #[TestWith([['moonrise' => 'something-else']])]
    #[TestWith([['argv' => ['php', 'artisan', 'touch']]])]
    public function an_event_that_is_neither_a_ping_nor_a_command_is_refused(array $event): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->handle($event, $this->context(60_000));
    }

    /** @param array<string, string> $values set where Symfony Process passes them on: getenv and $_SERVER */
    private function environment(array $values): void
    {
        foreach ($values as $name => $value) {
            putenv("{$name}={$value}");
            $_SERVER[$name] = $value;
        }
    }

    private function handler(): CommandHandler
    {
        return new CommandHandler($this->app['config'], new LogLine($this->stream), $this->directory, $this->stream);
    }

    /** @param list<string> $argv */
    private function command(array $argv): array
    {
        return ['moonrise' => 'command', 'launch' => self::LAUNCH, 'argv' => $argv];
    }

    private function context(int $remainingMs): Context
    {
        return new Context('request-1', (int) (microtime(true) * 1000) + $remainingMs, 'arn:aws:lambda:us-east-2:424242424242:function:moonrise-m0-cli', 'trace-1');
    }

    private function log(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }
}
