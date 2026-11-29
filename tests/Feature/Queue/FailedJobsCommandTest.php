<?php

// Feature tests for `moonrise:failed-jobs` (M5-D5, M5-D6), which the Queues page runs inside the environment: list --json pages failures 50 at a time, newest first, anchored so a page never repeats an earlier one while new failures arrive, and shows each one's uuid, place, logical queue, job, time, exception class and a masked one-line excerpt, never its payload or full exception; show prints one failure's masked exception (16 KB at most), never its payload; forget and retry take 1 to 100 uuids and never "all". Only the database-uuids store is read.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class FailedJobsCommandTest extends TestCase
{
    use RoutesQueues;

    private const string PAYLOAD_SECRET = 'payload-canary-7f3a';

    private const string TRACE_SECRET = 'trace-canary-91bc';

    /** What the last list printed (Artisan's output can be read once). */
    private string $printed = '';

    /** @var array<string, string> a #[DefineEnvironment] method (which runs first) may change it */
    private array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
        $app['config']->set('queue.failed', $this->failedJobStore);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->createFailedJobsTable();
    }

    protected function tearDown(): void
    {
        putenv('MOONRISE_TEST_TOKEN');
        $this->forgetRedisKeys();

        parent::tearDown();
    }

    #[Test]
    public function list_shows_fifty_failures_newest_first_and_never_a_payload_or_a_full_exception(): void
    {
        foreach (range(1, 55) as $number) {
            $this->fail_("job-{$number}", ['moonriseQueue' => 'reports', 'data' => ['secret' => self::PAYLOAD_SECRET]], "Report {$number} failed\n#0 ".self::TRACE_SECRET);
        }

        $page = $this->list();

        $this->assertCount(50, $page['failures']);
        $this->assertSame('job-55', $page['failures'][0]['uuid']);
        $this->assertSame(['uuid', 'connection', 'queue', 'logicalQueue', 'job', 'failedAt', 'exceptionClass', 'excerpt', 'deadLettered'], array_keys($page['failures'][0]));
        $this->assertSame(['database', 'reports-db', 'reports', 'RuntimeException', false], [$page['failures'][0]['connection'], $page['failures'][0]['queue'], $page['failures'][0]['logicalQueue'], $page['failures'][0]['exceptionClass'], $page['failures'][0]['deadLettered']]);
        $this->assertStringStartsWith('RuntimeException: Report 55 failed', $page['failures'][0]['excerpt']);
        $this->assertTrue($page['more']);
        $this->assertStringNotContainsString(self::PAYLOAD_SECRET, $this->printed);
        $this->assertStringNotContainsString(self::TRACE_SECRET, $this->printed);
    }

    #[Test]
    public function a_later_page_never_repeats_an_earlier_one_while_new_failures_arrive(): void
    {
        foreach (range(1, 55) as $number) {
            $this->fail_("job-{$number}");
        }

        $first = $this->list();
        foreach (range(56, 60) as $number) {
            $this->fail_("job-{$number}");
        }
        $second = $this->list(['--page' => 2, '--before' => $first['before']]);

        $firstUuids = array_column($first['failures'], 'uuid');
        $secondUuids = array_column($second['failures'], 'uuid');
        $this->assertSame([], array_intersect($firstUuids, $secondUuids));
        $this->assertSame(['job-5', 'job-4', 'job-3', 'job-2', 'job-1'], $secondUuids);
        $this->assertFalse($second['more']);
    }

    #[Test]
    public function the_excerpt_is_one_line_of_at_most_300_characters_with_environment_values_masked(): void
    {
        putenv('MOONRISE_TEST_TOKEN=abc123');
        $this->fail_('job-1', [], 'Token abc123 was refused '.str_repeat('z', 400));

        $excerpt = $this->list()['failures'][0]['excerpt'];

        $this->assertStringContainsString('[MOONRISE_TEST_TOKEN]', $excerpt);
        $this->assertStringNotContainsString('abc123', $excerpt);
        $this->assertLessThanOrEqual(300, mb_strlen($excerpt));
        $this->assertStringNotContainsString("\n", $excerpt);
    }

    #[Test]
    public function a_value_spanning_lines_is_masked_before_the_excerpts_line_is_taken(): void
    {
        putenv("MOONRISE_TEST_TOKEN=first-secret-part\nsecond-secret-part");
        $this->fail_('job-1', [], "Refused first-secret-part\nsecond-secret-part");

        $excerpt = $this->list()['failures'][0]['excerpt'];

        $this->assertStringNotContainsString('first-secret-part', $excerpt);
        $this->assertStringContainsString('[MOONRISE_TEST_TOKEN]', $excerpt);
    }

    #[Test]
    public function show_prints_one_masked_exception_at_most_16_kb_and_never_the_payload(): void
    {
        putenv('MOONRISE_TEST_TOKEN=abc123');
        $this->fail_('job-1', ['data' => ['secret' => self::PAYLOAD_SECRET]], 'Token abc123 failed'."\n".str_repeat('trace line'."\n", 4000));

        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'show', 'uuids' => ['job-1'], '--json' => true]));
        $shown = json_decode((string) Artisan::output(), true);

        $this->assertSame('job-1', $shown['uuid']);
        $this->assertStringContainsString('[MOONRISE_TEST_TOKEN]', $shown['exception']);
        $this->assertLessThanOrEqual(16 * 1024, strlen($shown['exception']));
        $this->assertStringNotContainsString(self::PAYLOAD_SECRET, json_encode($shown));
    }

    #[Test]
    public function forget_removes_the_named_failures(): void
    {
        $this->fail_('job-1');
        $this->fail_('job-2');
        $this->fail_('job-3');

        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'forget', 'uuids' => ['job-1', 'job-3'], '--json' => true]));

        $this->assertSame(['job-2'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    #[Test]
    public function all_and_more_than_100_uuids_are_refused_and_change_nothing(): void
    {
        $this->fail_('job-1');

        foreach (['retry', 'forget'] as $action) {
            $this->assertNotSame(0, Artisan::call('moonrise:failed-jobs', ['action' => $action, 'uuids' => ['all']]));
            $this->assertNotSame(0, Artisan::call('moonrise:failed-jobs', ['action' => $action, 'uuids' => array_map(fn (int $n): string => "job-{$n}", range(1, 101))]));
            $this->assertNotSame(0, Artisan::call('moonrise:failed-jobs', ['action' => $action, 'uuids' => []]));
        }

        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    #[Test]
    #[DefineEnvironment('useTheNullDriver')]
    public function a_store_other_than_database_uuids_is_refused(): void
    {
        $this->assertNotSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'list', '--json' => true]));
        $this->assertStringContainsString('database-uuids', (string) Artisan::output());
    }

    protected function useTheNullDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'null'];
    }

    /**
     * Records a failure on the database connection's reports-db queue.
     *
     * @param  array<string, mixed>  $payload
     */
    private function fail_(string $uuid, array $payload = [], string $message = 'It failed'): void
    {
        $this->app['queue.failer']->log('database', 'reports-db', self::failingPayload($uuid, $payload), new RuntimeException($message));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{failures: list<array<string, mixed>>, page: int, before: int, more: bool}
     */
    private function list(array $options = []): array
    {
        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'list', '--json' => true, ...$options]));
        $this->printed = (string) Artisan::output();

        return json_decode($this->printed, true);
    }
}
