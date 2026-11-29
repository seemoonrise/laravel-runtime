<?php

// Unit tests for QueueWorkOptions: the `queue:work` arguments a queue-work worker task runs with, built from what
// the compiler writes: MOONRISE_WORKER_QUEUES (connection:queue pairs in priority order), MOONRISE_WORKER_TIMEOUT
// and MOONRISE_QUEUE_WORK_OPTIONS (typed sleep, tries, backoff and memory, as JSON).

namespace Moonrise\Runtime\Tests\Unit\Queue;

use InvalidArgumentException;
use Moonrise\Runtime\Queue\QueueWorkOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class QueueWorkOptionsTest extends TestCase
{
    #[Test]
    public function it_builds_the_queue_work_arguments_in_priority_order(): void
    {
        $options = QueueWorkOptions::fromSettings(
            'leads-database:leads,leads-database:leads-background',
            '180',
            '{"sleep":3,"tries":5,"backoff":10,"memory":512}',
        );

        $this->assertSame([
            'leads-database',
            '--name='.QueueWorkOptions::WORKER_NAME,
            '--queue=leads,leads-background',
            '--timeout=180',
            '--sleep=3',
            '--tries=5',
            '--backoff=10',
            '--memory=512',
        ], $options->arguments());
    }

    #[Test]
    public function the_restart_threshold_is_the_memory_option_or_queue_works_default_of_128(): void
    {
        $this->assertSame(768, QueueWorkOptions::fromSettings('database:leads', null, '{"memory":768}')->memoryThresholdMegabytes());
        $this->assertSame(128, QueueWorkOptions::fromSettings('database:leads', null, '{"tries":3}')->memoryThresholdMegabytes());
        $this->assertSame(128, QueueWorkOptions::fromSettings('database:leads', null, null)->memoryThresholdMegabytes());
    }

    #[Test]
    public function options_left_out_keep_queue_works_defaults(): void
    {
        $options = QueueWorkOptions::fromSettings('redis:default', null, null);

        $this->assertSame(['redis', '--name=moonrise', '--queue=default'], $options->arguments());
    }

    #[Test]
    public function a_backoff_list_becomes_queue_works_comma_list(): void
    {
        $options = QueueWorkOptions::fromSettings('redis:default', null, '{"backoff":[10,30,90]}');

        $this->assertContains('--backoff=10,30,90', $options->arguments());
    }

    #[Test]
    public function two_connections_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('redis, leads-database');

        QueueWorkOptions::fromSettings('redis:default,leads-database:leads', null, null);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['default'])]
    #[TestWith(['redis:'])]
    #[TestWith([':default'])]
    #[TestWith(['redis:default,'])]
    public function a_malformed_queue_list_names_the_variable(string $queues): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MOONRISE_WORKER_QUEUES');

        QueueWorkOptions::fromSettings($queues, null, null);
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['-5'])]
    #[TestWith(['ten'])]
    public function a_timeout_that_is_not_a_positive_number_names_the_variable(string $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MOONRISE_WORKER_TIMEOUT');

        QueueWorkOptions::fromSettings('redis:default', $timeout, null);
    }

    #[Test]
    #[TestWith(['not json', 'MOONRISE_QUEUE_WORK_OPTIONS'])]
    #[TestWith(['[3]', 'MOONRISE_QUEUE_WORK_OPTIONS'])]
    #[TestWith(['{"rest":1}', 'rest'])]
    #[TestWith(['{"sleep":"3"}', 'sleep'])]
    #[TestWith(['{"sleep":-1}', 'sleep'])]
    #[TestWith(['{"tries":1.5}', 'tries'])]
    #[TestWith(['{"memory":0}', 'memory'])]
    #[TestWith(['{"backoff":[]}', 'backoff'])]
    #[TestWith(['{"backoff":[10,"x"]}', 'backoff'])]
    public function malformed_options_are_refused_by_name(string $json, string $named): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($named);

        QueueWorkOptions::fromSettings('redis:default', null, $json);
    }
}
