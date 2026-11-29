<?php

// Unit test for the web-ready line's lock between two processes of one task (M8 Task 2): the line names the first
// health check whose response was ready, even when that process gets to its terminating callbacks after a later one
// (terminable middleware runs first and can stall), so the lock is claimed when the response is ready.

namespace Moonrise\Runtime\Tests\Unit\Http;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Moonrise\Runtime\Drain\TaskIdentity;
use Moonrise\Runtime\Http\WebReadyLine;
use Moonrise\Runtime\Logging\LogLine;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WebReadyLineTest extends TestCase
{
    private string $statePath;

    /** @var resource */
    private mixed $log;

    protected function setUp(): void
    {
        $this->statePath = sys_get_temp_dir().'/moonrise-web-ready-unit-'.bin2hex(random_bytes(6));
        $this->log = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        exec('rm -rf '.escapeshellarg($this->statePath));
    }

    #[Test]
    public function the_first_ready_response_wins_even_when_its_process_terminates_last(): void
    {
        [$first, $second] = [$this->process(), $this->process()];
        $healthy = new RequestHandled(Request::create('/up'), new Response('up'));

        CarbonImmutable::setTestNow('2026-10-24T09:15:00.000Z');
        $first->diagnosing();
        $first->handled($healthy);

        CarbonImmutable::setTestNow('2026-10-24T09:15:05.000Z');
        $second->diagnosing();
        $second->handled($healthy);
        $second->terminating();
        $first->terminating();

        rewind($this->log);
        $this->assertSame(
            ['{"moonrise":"web-ready","task":"arn:aws:ecs:us-east-2:123456789012:task/moonrise-t/abc","release":42,"at":"2026-10-24T09:15:00.000Z"}'],
            array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->log)))),
        );
    }

    private function process(): WebReadyLine
    {
        $task = new class implements TaskIdentity
        {
            public function taskArn(): ?string
            {
                return 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-t/abc';
            }
        };

        return new WebReadyLine(new LogLine($this->log), $task, 42, $this->statePath);
    }
}
