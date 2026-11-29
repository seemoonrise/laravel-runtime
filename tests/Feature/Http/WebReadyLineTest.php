<?php

// Feature tests for M8's web-ready line: the first successful health check (/up) of each web task logs
// {"moonrise":"web-ready","task":...,"release":...,"at":...} once, after its response, and never again in that task,
// whichever of its processes answers next (a lock file under the state path, /tmp/moonrise). A failed health check
// logs nothing, nor does any other request. Only web tasks log it: console processes (queue workers, Horizon, the
// scheduler) and processes outside an ECS task (Lambda, local development) never do.

namespace Moonrise\Runtime\Tests\Feature\Http;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Event;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

final class WebReadyLineTest extends TestCase
{
    use SetsEnvironment;

    private const string TASK = 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-t/0123456789abcdef';

    private string $statePath;

    /** @var resource */
    private mixed $log;

    private bool $inConsole = false;

    private ?string $metadataUri = 'http://169.254.170.2/v4/task-abc';

    protected function setUp(): void
    {
        $this->statePath = sys_get_temp_dir().'/moonrise-web-ready-'.bin2hex(random_bytes(6));
        $this->log = fopen('php://memory', 'w+');
        $this->setEnvironment('APP_RUNNING_IN_CONSOLE', 'false');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreEnvironment();
        exec('rm -rf '.escapeshellarg($this->statePath));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.release', '42');
        $app['config']->set('moonrise.drain.state_path', $this->statePath);
        $app['config']->set('moonrise.ecs.metadata_uri', $this->metadataUri);

        $app->instance(LogLine::class, new LogLine($this->log));
        $app->instance(TaskIdentity::class, new class(self::TASK) implements TaskIdentity
        {
            public function __construct(private readonly string $arn) {}

            public function taskArn(): ?string
            {
                return $this->arn;
            }
        });
    }

    protected function defineRoutes($router): void
    {
        $router->get('/up', function () {
            try {
                Event::dispatch(new DiagnosingHealth);
            } catch (Throwable $exception) {
                return response('down: '.$exception->getMessage(), 500);
            }

            return response('up');
        });
        $router->get('/dashboard', fn () => 'ok');
    }

    #[Test]
    public function the_first_successful_health_check_logs_once(): void
    {
        CarbonImmutable::setTestNow('2026-10-24T09:15:02.345Z');

        $this->get('/up')->assertOk();

        $this->assertSame([['moonrise' => 'web-ready', 'task' => self::TASK, 'release' => 42, 'at' => '2026-10-24T09:15:02.345Z']], $this->lines());
    }

    #[Test]
    public function later_health_checks_never_log_it_again(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/up')->assertOk();

        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function another_process_of_the_same_task_never_logs_it_again(): void
    {
        $this->get('/up')->assertOk();
        $this->refreshApplication();
        $this->get('/up')->assertOk();

        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function a_failed_health_check_logs_nothing_and_the_first_healthy_one_still_logs(): void
    {
        $healthy = false;
        Event::listen(DiagnosingHealth::class, function () use (&$healthy): void {
            if (! $healthy) {
                throw new RuntimeException('the database is not up yet');
            }
        });

        $this->get('/up')->assertStatus(500);
        $this->assertSame([], $this->lines());

        $healthy = true;
        $this->get('/up')->assertOk();
        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function any_other_request_logs_nothing(): void
    {
        $this->get('/dashboard')->assertOk();

        $this->assertSame([], $this->lines());
        $this->assertFileDoesNotExist($this->statePath.'/web-ready');
    }

    #[Test]
    public function a_console_process_never_logs_it(): void
    {
        $this->setEnvironment('APP_RUNNING_IN_CONSOLE', 'true');
        $this->refreshApplication();

        $this->get('/up')->assertOk();

        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function a_process_outside_an_ecs_task_never_logs_it(): void
    {
        $this->metadataUri = null;
        $this->refreshApplication();

        $this->get('/up')->assertOk();

        $this->assertSame([], $this->lines());
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->log);
        $lines = array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->log))));

        return array_map(fn (string $line) => (array) json_decode($line, true), $lines);
    }
}
