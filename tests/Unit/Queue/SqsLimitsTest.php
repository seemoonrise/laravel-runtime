<?php

// Unit tests for SqsLimits: only an SQS connection has limits, 900 s of delay and 1 MiB of payload (M5-D16; Moonrise's queues never lower SQS's default size), and a connection whose Laravel overflow storage takes large payloads has no payload limit.

namespace Moonrise\Runtime\Tests\Unit\Queue;

use Illuminate\Config\Repository;
use Moonrise\Runtime\Lambda\Exceptions\DelayTooLongForSqs;
use Moonrise\Runtime\Queue\Exceptions\PayloadTooLargeForSqs;
use Moonrise\Runtime\Queue\SqsLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqsLimitsTest extends TestCase
{
    #[Test]
    public function only_sqs_connections_have_a_payload_limit(): void
    {
        $limits = $this->limits();

        $this->assertSame(1048576, $limits->payloadLimitFor('sqs'));
        $this->assertNull($limits->payloadLimitFor('redis'));
        $this->assertNull($limits->payloadLimitFor('unknown'));
        $this->assertNull($limits->payloadLimitFor('overflowing'));
    }

    #[Test]
    public function a_payload_over_the_limit_is_refused_naming_the_job_and_the_size(): void
    {
        $this->limits()->assertPayloadFits('sqs', 1048576, 'App\\Jobs\\Report', 'reports');

        $this->expectException(PayloadTooLargeForSqs::class);
        $this->expectExceptionMessage('App\\Jobs\\Report is 1048577 bytes');

        $this->limits()->assertPayloadFits('sqs', 1048577, 'App\\Jobs\\Report', 'reports');
    }

    #[Test]
    public function a_delay_over_900_seconds_is_refused_on_sqs_only(): void
    {
        $this->limits()->assertDelayFits('sqs', 900, 'reports');
        $this->limits()->assertDelayFits('redis', 3600, 'reports');

        $this->expectException(DelayTooLongForSqs::class);

        $this->limits()->assertDelayFits('sqs', 901, 'reports');
    }

    private function limits(): SqsLimits
    {
        return new SqsLimits(new Repository(['queue' => ['connections' => [
            'sqs' => ['driver' => 'sqs'],
            'redis' => ['driver' => 'redis'],
            'overflowing' => ['driver' => 'sqs', 'overflow' => ['enabled' => true]],
        ]]]));
    }
}
