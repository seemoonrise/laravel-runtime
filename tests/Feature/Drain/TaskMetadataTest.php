<?php

// Feature tests for TaskMetadata: this task's ARN, from the ECS task metadata endpoint v4
// (GET ${ECS_CONTAINER_METADATA_URI_V4}/task -> {"TaskARN": ...}). It is asked once and remembered; a failure
// is not fatal (the ARN is unknown for now) and is retried after a minute, not on every call.

namespace Moonrise\Runtime\Tests\Feature\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Moonrise\Runtime\Drain\TaskMetadata;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class TaskMetadataTest extends TestCase
{
    private const string URI = 'http://169.254.170.2/v4/abc-123';

    private const string ARN = 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-a1b2c3/0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        CarbonImmutable::setTestNow('2026-10-23 06:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function it_reads_the_task_arn_once_and_remembers_it(): void
    {
        Http::fake([self::URI.'/task' => Http::response(['TaskARN' => self::ARN, 'Family' => 'moonrise-a1b2c3-horizon'])]);
        $metadata = new TaskMetadata(Http::getFacadeRoot(), self::URI);

        $this->assertSame(self::ARN, $metadata->taskArn());
        $this->assertSame(self::ARN, $metadata->taskArn());
        Http::assertSentCount(1);
    }

    #[Test]
    public function without_the_metadata_endpoint_the_arn_is_unknown(): void
    {
        Http::fake();

        $this->assertNull((new TaskMetadata(Http::getFacadeRoot(), null))->taskArn());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_failure_is_unknown_for_now_and_retried_after_a_minute(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls === 1 ? throw new ConnectionException('Connection refused') : Http::response(['TaskARN' => self::ARN]);
        });
        $metadata = new TaskMetadata(Http::getFacadeRoot(), self::URI);

        $this->assertNull($metadata->taskArn());
        $this->assertNull($metadata->taskArn());

        CarbonImmutable::setTestNow('2026-10-23 06:01:01');

        $this->assertSame(self::ARN, $metadata->taskArn());
        $this->assertSame(2, $calls);
    }
}
