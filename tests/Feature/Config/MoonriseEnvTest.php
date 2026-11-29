<?php

// End-to-end tests for bin/moonrise-env, run as a real process with an exact environment against a fake AWS server
// (tests/Support/FakeAws): the image ENTRYPOINT `moonrise-env exec -- <command>` (M3-D8). A fake `artisan` in the
// working directory stands in for `php artisan config:cache`; the child is a PHP one-liner that reports what it saw.

namespace Moonrise\Runtime\Tests\Feature\Config;

use Moonrise\Runtime\Config\ConfigBundle;
use Moonrise\Runtime\Tests\Support\FakeAws\FakeAwsServer;
use Moonrise\Runtime\Tests\Support\Processes;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
final class MoonriseEnvTest extends TestCase
{
    private const string CANARY = 'canary-5e1d3c7b9a2f';

    private const string NAMESPACE_PREFIX = '/moonrise/a1b2c3/config/v4/';

    private const string CHILD = <<<'PHP'
        file_put_contents(getenv('CHILD_REPORT'), json_encode(getenv()));
        exit((int) getenv('CHILD_EXIT'));
        PHP;

    private const string FAKE_ARTISAN = <<<'PHP'
        <?php
        // Stands in for Laravel's artisan: records what config:cache was run with, and fails when asked to.
        file_put_contents(__DIR__.'/artisan.log', json_encode(['argv' => array_slice($argv, 1), 'environment' => getenv()]).PHP_EOL, FILE_APPEND);
        if (getenv('FAKE_ARTISAN_FAILS') === '1') {
            fwrite(STDERR, 'Configuration could not be cached: '.getenv('FIXTURE_SECRET').PHP_EOL);
            exit(1);
        }
        echo 'Configuration cached successfully.'.PHP_EOL;
        PHP;

    private string $directory;

    private FakeAwsServer $aws;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-env-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/state', recursive: true);
        mkdir($this->directory.'/app');
        file_put_contents($this->directory.'/app/artisan', self::FAKE_ARTISAN);

        $this->aws = FakeAwsServer::start($this->directory.'/state');
    }

    protected function tearDown(): void
    {
        $this->aws->stop();
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    #[Test]
    public function without_a_config_reference_the_command_runs_unchanged(): void
    {
        $result = $this->start(['FIXTURE_PLAIN' => 'from the task definition', 'CHILD_EXIT' => '7']);

        $this->assertSame(7, $result['exit'], $result['stderr']);
        $this->assertSame('from the task definition', $this->childSaw()['FIXTURE_PLAIN']);
        $this->assertFileDoesNotExist($this->artisanLog());
        $this->assertSame([], $this->aws->requests());
    }

    #[Test]
    public function a_container_reads_three_chunks_in_one_request_and_the_child_sees_the_variables(): void
    {
        $variables = $this->manyVariables(180);
        $environment = $this->container($this->publish($variables, expectedChunks: 3));

        $result = $this->start($environment);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertSame($variables['FIXTURE_VAR_180'], $this->childSaw()['FIXTURE_VAR_180']);
        $this->assertSame($variables['FIXTURE_VAR_001'], $this->childSaw()['FIXTURE_VAR_001']);
        $requests = $this->aws->requests('ssm');
        $this->assertCount(1, $requests);
        $this->assertSame([self::NAMESPACE_PREFIX.'0', self::NAMESPACE_PREFIX.'1', self::NAMESPACE_PREFIX.'2'], $requests[0]['names']);
    }

    #[Test]
    public function a_container_caches_the_config_with_the_merged_environment_before_the_command_starts(): void
    {
        $environment = $this->container($this->publish(['FIXTURE_SECRET' => self::CANARY]));

        $result = $this->start($environment);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $runs = $this->artisanRuns();
        $this->assertCount(1, $runs);
        $this->assertSame(['config:cache'], $runs[0]['argv']);
        $this->assertSame(self::CANARY, $runs[0]['environment']['FIXTURE_SECRET']);
    }

    #[Test]
    public function a_failed_config_cache_fails_the_start_without_printing_secrets(): void
    {
        $environment = $this->container($this->publish(['FIXTURE_SECRET' => self::CANARY])) + ['FAKE_ARTISAN_FAILS' => '1'];

        $result = $this->start($environment);

        $this->assertSame(1, $result['exit']);
        $this->assertFileDoesNotExist($this->childReport());
        $this->assertStringContainsString('config:cache', $result['stderr']);
        $this->assertStringContainsString('Configuration could not be cached', $result['stderr']);
        $this->assertNoCanary($result);
    }

    #[Test]
    public function the_ssm_read_signs_with_the_task_role_not_with_keys_in_the_environment(): void
    {
        $environment = $this->container($this->publish(['FIXTURE_A' => 'a'])) + [
            'AWS_ACCESS_KEY_ID' => 'AKIAJUNKFROMENV',
            'AWS_SECRET_ACCESS_KEY' => 'junk',
        ];

        $result = $this->start($environment);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertSame('ASIAFAKEROLE', $this->aws->requests('ssm')[0]['signedWith']);
    }

    #[Test]
    public function lambda_only_merges_and_leaves_bref_references_for_bref(): void
    {
        $environment = $this->lambda($this->publish(['FIXTURE_A' => 'merged'])) + ['APP_KEY' => 'bref-ssm:/moonrise/a1b2c3/secrets/app-key'];

        $result = $this->start($environment);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertSame('merged', $this->childSaw()['FIXTURE_A']);
        $this->assertSame('bref-ssm:/moonrise/a1b2c3/secrets/app-key', $this->childSaw()['APP_KEY']);
        $this->assertFileDoesNotExist($this->artisanLog());
        $this->assertSame('ASIALAMBDAROLE', $this->aws->requests('ssm')[0]['signedWith']);
    }

    #[Test]
    public function a_missing_chunk_fails_closed(): void
    {
        $reference = $this->publish($this->manyVariables(180), expectedChunks: 3);
        $parameters = $this->parameters();
        unset($parameters[self::NAMESPACE_PREFIX.'1']);
        $this->aws->putParameters($parameters);

        $result = $this->start($this->container($reference));

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString(self::NAMESPACE_PREFIX.'1', $result['stderr']);
        $this->assertFileDoesNotExist($this->childReport());
    }

    #[Test]
    public function a_hash_mismatch_fails_closed(): void
    {
        $reference = $this->publish(['FIXTURE_SECRET' => self::CANARY]);
        $reference['MOONRISE_CONFIG_SHA256'] = hash('sha256', 'another version');

        $result = $this->start($this->container($reference));

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('MOONRISE_CONFIG_SHA256', $result['stderr']);
        $this->assertFileDoesNotExist($this->childReport());
        $this->assertNoCanary($result);
    }

    #[Test]
    public function a_name_moonrise_always_sets_is_refused_by_name(): void
    {
        $result = $this->start($this->container($this->publish(['APP_DEBUG' => self::CANARY])));

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('APP_DEBUG', $result['stderr']);
        $this->assertFileDoesNotExist($this->childReport());
        $this->assertNoCanary($result);
    }

    #[Test]
    public function a_name_already_set_is_refused_by_name(): void
    {
        $environment = $this->container($this->publish(['DB_HOST' => self::CANARY])) + ['DB_HOST' => 'managed.example.com'];

        $result = $this->start($environment);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('DB_HOST', $result['stderr']);
        $this->assertFileDoesNotExist($this->childReport());
        $this->assertNoCanary($result);
    }

    #[Test]
    public function a_successful_start_prints_no_secret(): void
    {
        $result = $this->start($this->container($this->publish(['FIXTURE_SECRET' => self::CANARY])));

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertStringNotContainsString(self::CANARY, $result['stderr']);
    }

    #[Test]
    public function a_reference_outside_ecs_and_lambda_fails_closed(): void
    {
        $result = $this->start($this->publish(['FIXTURE_A' => 'a']) + ['AWS_REGION' => 'us-east-2']);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('ECS_CONTAINER_METADATA_URI_V4', $result['stderr']);
        $this->assertFileDoesNotExist($this->childReport());
    }

    #[Test]
    public function anything_but_exec_dash_dash_command_is_a_usage_error(): void
    {
        $result = Processes::run([PHP_BINARY, $this->binary(), 'run', 'php'], $this->baseEnvironment(), $this->directory.'/app');

        $this->assertSame(64, $result['exit']);
        $this->assertStringContainsString('moonrise-env exec -- <command>', $result['stderr']);
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function start(array $environment): array
    {
        $command = [PHP_BINARY, $this->binary(), 'exec', '--', PHP_BINARY, '-r', self::CHILD];

        return Processes::run($command, $environment + $this->baseEnvironment(), $this->directory.'/app');
    }

    /**
     * Stores the variables as chunks on the fake SSM and returns the reference the task definition would carry.
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private function publish(array $variables, int $expectedChunks = 1): array
    {
        $canonical = ConfigBundle::canonicalJson($variables);
        $chunks = str_split($canonical, ConfigBundle::CHUNK_BYTES);
        $this->assertCount($expectedChunks, $chunks);

        $parameters = [];

        foreach ($chunks as $index => $chunk) {
            $parameters[self::NAMESPACE_PREFIX.$index] = $chunk;
        }

        $this->aws->putParameters($parameters);

        return ['MOONRISE_CONFIG_PARAMETERS' => implode(',', array_keys($parameters)), 'MOONRISE_CONFIG_SHA256' => hash('sha256', $canonical)];
    }

    /** @return array<string, string> */
    private function parameters(): array
    {
        return json_decode((string) file_get_contents($this->directory.'/state/ssm.json'), true);
    }

    /**
     * @param  array<string, string>  $reference
     * @return array<string, string>
     */
    private function container(array $reference): array
    {
        return $reference + [
            'ECS_CONTAINER_METADATA_URI_V4' => $this->aws->url('/metadata'),
            'AWS_CONTAINER_CREDENTIALS_FULL_URI' => $this->aws->url('/creds'),
            'AWS_REGION' => 'us-east-2',
            'AWS_ENDPOINT_URL' => $this->aws->url(),
        ];
    }

    /**
     * @param  array<string, string>  $reference
     * @return array<string, string>
     */
    private function lambda(array $reference): array
    {
        return $reference + [
            'AWS_LAMBDA_FUNCTION_NAME' => 'moonrise-a1b2c3-web',
            'AWS_ACCESS_KEY_ID' => 'ASIALAMBDAROLE',
            'AWS_SECRET_ACCESS_KEY' => 'lambda-secret',
            'AWS_SESSION_TOKEN' => 'lambda-token',
            'AWS_REGION' => 'us-east-2',
            'AWS_ENDPOINT_URL' => $this->aws->url(),
        ];
    }

    /** @return array<string, string> */
    private function baseEnvironment(): array
    {
        return [
            'PATH' => '/usr/bin:/bin',
            'HOME' => $this->directory,
            'CHILD_REPORT' => $this->childReport(),
            'CHILD_EXIT' => '0',
        ];
    }

    /** @return array<string, string> */
    private function manyVariables(int $count): array
    {
        $variables = [];

        foreach (range(1, $count) as $index) {
            $variables[sprintf('FIXTURE_VAR_%03d', $index)] = hash('sha1', "value-{$index}");
        }

        return $variables;
    }

    /** @return array<string, string> */
    private function childSaw(): array
    {
        $this->assertFileExists($this->childReport(), 'The command never ran.');

        return json_decode((string) file_get_contents($this->childReport()), true);
    }

    /** @return list<array{argv: list<string>, environment: array<string, string>}> */
    private function artisanRuns(): array
    {
        $lines = is_file($this->artisanLog()) ? file($this->artisanLog(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(fn (string $line) => json_decode($line, true), $lines);
    }

    /** @param array{stdout: string, stderr: string} $result */
    private function assertNoCanary(array $result): void
    {
        $this->assertStringNotContainsString(self::CANARY, $result['stdout']);
        $this->assertStringNotContainsString(self::CANARY, $result['stderr']);
    }

    private function binary(): string
    {
        return dirname(__DIR__, 3).'/bin/moonrise-env';
    }

    private function childReport(): string
    {
        return $this->directory.'/child.json';
    }

    private function artisanLog(): string
    {
        return $this->directory.'/app/artisan.log';
    }
}
