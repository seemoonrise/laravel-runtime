<?php

// Feature tests for `php artisan moonrise:deploy-commands`, the one-off task's command override (M3 Task 12): it runs
// MOONRISE_DEPLOY_COMMANDS (a JSON list of argv lists, no shell) in order, stops at the first failure with that
// command's exit code, and logs {"moonrise":"deploy-command",...} lines the operator reads from the task's log stream.

namespace Moonrise\Runtime\Tests\Feature\Console;

use Moonrise\Runtime\Console\DeployCommandsCommand;
use Moonrise\Runtime\Deploy\DeployCommandList;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Logging\OutputMask;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class DeployCommandsCommandTest extends TestCase
{
    /** @var resource */
    private $stream;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stream = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->stream));
        $this->directory = sys_get_temp_dir().'/moonrise-deploy-commands-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function it_runs_every_command_in_order(): void
    {
        $this->configure([$this->append('a'), $this->append('b')]);

        $this->artisan('moonrise:deploy-commands')->assertSuccessful();

        $this->assertSame('ab', file_get_contents($this->directory.'/order'));
        $this->assertSame(
            [['started', 0, null], ['finished', 0, 0], ['started', 1, null], ['finished', 1, 0]],
            array_map(fn (array $line) => [$line['event'], $line['index'], $line['exit'] ?? null], $this->lines('deploy-command')),
        );
        $this->assertSame([['outcome' => 'succeeded', 'exit' => 0, 'ran' => 2, 'count' => 2]], $this->summaries());
    }

    #[Test]
    public function the_commands_option_runs_its_own_list_whatever_the_config_says(): void
    {
        $this->configure([$this->append('config')]);

        $this->artisan('moonrise:deploy-commands', ['--commands' => json_encode([$this->append('first')])])->assertSuccessful();
        $this->artisan('moonrise:deploy-commands', ['--commands' => json_encode([$this->append('second'), [PHP_BINARY, '-r', 'exit(4);'], $this->append('never')])])->assertExitCode(4);

        $this->assertSame('firstsecond', file_get_contents($this->directory.'/order'), 'Each ran its own list, and the second stopped at its failure.');
    }

    #[Test]
    public function on_lambda_only_php_artisan_commands_run_from_the_option_or_the_config(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = '/var/task';

        try {
            $this->artisan('moonrise:deploy-commands', ['--commands' => json_encode([['sh', '-c', 'touch '.$this->directory.'/pwned']])])->assertExitCode(DeployCommandsCommand::EXIT_INVALID);
            $this->configure([['sh', '-c', 'touch '.$this->directory.'/pwned']]);
            $this->artisan('moonrise:deploy-commands')->assertExitCode(DeployCommandsCommand::EXIT_INVALID);
        } finally {
            unset($_SERVER['LAMBDA_TASK_ROOT']);
        }

        $this->assertFileDoesNotExist($this->directory.'/pwned');
    }

    #[Test]
    public function environment_values_in_a_commands_arguments_are_masked_in_its_lines(): void
    {
        putenv("MOONRISE_TEST_SECRET=secret'with-quote");

        try {
            $this->artisan('moonrise:deploy-commands', ['--commands' => json_encode([[PHP_BINARY, '-r', 'exit(0);', '--', "--token=secret'with-quote"]])])->assertSuccessful();
        } finally {
            putenv('MOONRISE_TEST_SECRET');
        }

        rewind($this->stream);
        $this->assertStringNotContainsString('with-quote', (string) stream_get_contents($this->stream));
    }

    #[Test]
    public function an_invalid_commands_option_runs_nothing_and_exits_78(): void
    {
        $this->configure([$this->append('config')]);

        $this->artisan('moonrise:deploy-commands', ['--commands' => '"sh -c whoami"'])->assertExitCode(DeployCommandsCommand::EXIT_INVALID);

        $this->assertFileDoesNotExist($this->directory.'/order');
    }

    #[Test]
    public function it_stops_at_the_first_failure_with_that_commands_exit_code(): void
    {
        $this->configure([$this->append('a'), [PHP_BINARY, '-r', 'exit(3);'], $this->append('never')]);

        $this->artisan('moonrise:deploy-commands')->assertExitCode(3);

        $this->assertSame('a', file_get_contents($this->directory.'/order'));
        $this->assertSame(3, $this->lines('deploy-command')[3]['exit']);
        $this->assertSame([['outcome' => 'failed', 'exit' => 3, 'ran' => 2, 'count' => 3]], $this->summaries());
    }

    #[Test]
    public function each_line_names_its_command(): void
    {
        $this->configure([[PHP_BINARY, '-r', 'echo 1;']]);

        $this->artisan('moonrise:deploy-commands')->assertSuccessful();

        $masked = DeployCommandList::display(array_map(OutputMask::ofThisProcess()->apply(...), [PHP_BINARY, '-r', 'echo 1;']));
        $this->assertSame($masked, $this->lines('deploy-command')[0]['command'], 'Each argument as shown with environment values masked (paths included).');
        $this->assertIsFloat($this->lines('deploy-command')[1]['seconds']);
    }

    #[Test]
    public function a_commands_output_reaches_the_log_stream(): void
    {
        $this->configure([[PHP_BINARY, '-r', 'echo "Migrated: 2026_10_23_000000_create_job_attempts_table";']]);

        $this->artisan('moonrise:deploy-commands')
            ->expectsOutputToContain('Migrated: 2026_10_23_000000_create_job_attempts_table')
            ->assertSuccessful();
    }

    #[Test]
    public function arguments_reach_the_command_as_they_are_without_a_shell(): void
    {
        $this->configure([[PHP_BINARY, '-r', 'echo $argv[1];', '$(touch '.$this->directory.'/pwned); echo shell']]);

        $this->artisan('moonrise:deploy-commands')->assertSuccessful();

        $this->assertFileDoesNotExist($this->directory.'/pwned');
    }

    #[Test]
    public function an_empty_list_runs_nothing_and_succeeds(): void
    {
        $this->configure([]);

        $this->artisan('moonrise:deploy-commands')->assertSuccessful();

        $this->assertSame([['outcome' => 'succeeded', 'exit' => 0, 'ran' => 0, 'count' => 0]], $this->summaries());
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['not json'])]
    #[TestWith(['{"0":["php"]}'])]
    #[TestWith(['[[]]'])]
    #[TestWith(['[["php", 3]]'])]
    #[TestWith(['["php artisan migrate"]'])]
    public function a_missing_or_malformed_list_runs_nothing_and_says_which_variable(?string $commands): void
    {
        config()->set('moonrise.deploy.commands', $commands);

        $this->artisan('moonrise:deploy-commands')
            ->expectsOutputToContain('MOONRISE_DEPLOY_COMMANDS')
            ->assertExitCode(DeployCommandsCommand::EXIT_INVALID);

        $this->assertSame([], $this->lines('deploy-command'));
        $this->assertSame('invalid', $this->summaries()[0]['outcome']);
    }

    /** @param list<list<string>> $commands */
    private function configure(array $commands): void
    {
        config()->set('moonrise.deploy.commands', json_encode($commands));
    }

    /** @return list<string> */
    private function append(string $text): array
    {
        return [PHP_BINARY, '-r', 'file_put_contents($argv[1], $argv[2], FILE_APPEND);', $this->directory.'/order', $text];
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $event): array
    {
        rewind($this->stream);
        $lines = array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", (string) stream_get_contents($this->stream))));

        return array_values(array_filter($lines, fn (array $line) => $line['moonrise'] === $event));
    }

    /** @return list<array<string, mixed>> */
    private function summaries(): array
    {
        return array_map(fn (array $line) => array_diff_key($line, ['moonrise' => true]), $this->lines('deploy-commands'));
    }
}
