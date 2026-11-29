<?php

// Feature tests for M6-D1's ACL-free disks next to other providers: an s3 disk a provider already resolved (and still
// holds) sends no ACL, and an s3 builder a provider registers while booting still builds every disk, with the ACL
// removed only for Moonrise's buckets, even when it shares one client between disks or returns a plain adapter.

namespace Moonrise\Runtime\Tests\Feature\Resources;

use Illuminate\Support\Facades\Storage;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Resources\AclFreeDisks;
use Moonrise\Runtime\Tests\Support\Resources\BuildsS3DisksItself;
use Moonrise\Runtime\Tests\Support\Resources\FakeS3;
use Moonrise\Runtime\Tests\Support\Resources\HoldsADiskBuiltWhileBooting;
use Moonrise\Runtime\Tests\Support\Resources\HoldsTheDefaultDiskEarly;
use Moonrise\Runtime\Tests\Support\Resources\ResolvesTheS3DiskEarly;
use Moonrise\Runtime\Tests\Support\Resources\SharesOneS3Client;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class EarlyFilesystemTest extends TestCase
{
    use SetsEnvironment;

    private const string UPLOADS = 'moonrise-t-uploads--123456789012-us-east-2-an';

    private const string ELSEWHERE = 'someone-elses-bucket';

    private FakeS3 $s3;

    /** @var resource */
    private mixed $log;

    /** @var list<class-string> */
    private array $earlier = [];

    protected function getPackageProviders($app): array
    {
        return [...$this->earlier, MoonriseServiceProvider::class];
    }

    protected function setUp(): void
    {
        $this->s3 = new FakeS3;
        $this->log = fopen('php://memory', 'w+');
        $this->setEnvironment('MOONRISE_BUCKET_UPLOADS', self::UPLOADS);

        parent::setUp();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('filesystems.default', 's3');
        $app['config']->set('filesystems.disks.s3', $this->diskOn(self::UPLOADS));
        $app['config']->set('filesystems.disks.elsewhere', $this->diskOn(self::ELSEWHERE));
    }

    protected function defineEnvironment($app): void
    {
        $app->instance(LogLine::class, new LogLine($this->log));
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
        BuildsS3DisksItself::$built = 0;
        HoldsTheDefaultDiskEarly::$held = null;
        HoldsADiskBuiltWhileBooting::$held = null;
        AclFreeDisks::$flysystemConfigProperty = 'config';
        SharesOneS3Client::$client = null;

        parent::tearDown();
    }

    #[Test]
    public function a_disk_resolved_before_moonrise_booted_is_built_again_without_the_acl(): void
    {
        $this->earlier = [ResolvesTheS3DiskEarly::class];
        $this->refreshApplication();

        Storage::disk('s3')->put('a.txt', 'one');

        $this->assertSame(['PutObject'], $this->s3->operations(self::UPLOADS));
        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    #[Test]
    public function an_s3_builder_another_provider_registers_still_builds_the_disk_without_the_acl(): void
    {
        $this->earlier = [BuildsS3DisksItself::class];
        $this->refreshApplication();

        Storage::disk('s3')->put('a.txt', 'one');

        $this->assertSame(1, BuildsS3DisksItself::$built);
        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    #[Test]
    public function a_disk_another_provider_holds_from_before_moonrise_registered_sends_no_acl_and_copies_without_reading_one(): void
    {
        $this->earlier = [HoldsTheDefaultDiskEarly::class];
        $this->refreshApplication();

        HoldsTheDefaultDiskEarly::$held->put('a.txt', 'one');
        HoldsTheDefaultDiskEarly::$held->copy('a.txt', 'c.txt');
        $this->app['filesystem.disk']->put('b.txt', 'two');

        $this->assertSame(['PutObject', 'HeadObject', 'CopyObject', 'PutObject'], $this->s3->operations(self::UPLOADS));
        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    #[Test]
    public function a_client_shared_with_another_bucket_keeps_that_buckets_acl(): void
    {
        $this->earlier = [SharesOneS3Client::class];
        $this->refreshApplication();

        Storage::disk('s3')->put('a.txt', 'one', 'public');
        Storage::disk('elsewhere')->put('a.txt', 'one', 'public');

        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
        $this->assertSame(['PutObject'], $this->s3->operationsWithAcl(self::ELSEWHERE));
    }

    #[Test]
    public function a_disk_built_while_booting_is_fixed_in_place_and_logs_nothing(): void
    {
        $this->earlier = [HoldsADiskBuiltWhileBooting::class];
        $this->refreshApplication();

        HoldsADiskBuiltWhileBooting::$held->put('a.txt', 'one');
        HoldsADiskBuiltWhileBooting::$held->copy('a.txt', 'b.txt');

        $this->assertSame(['PutObject', 'HeadObject', 'CopyObject'], $this->s3->operations(self::UPLOADS));
        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
        $this->assertSame(HoldsADiskBuiltWhileBooting::$held, Storage::disk('s3'));
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function without_flysystems_setting_the_disk_is_rebuilt_and_the_app_still_boots(): void
    {
        AclFreeDisks::$flysystemConfigProperty = 'aPropertyAFlysystemUpgradeRemoved';
        $this->earlier = [HoldsADiskBuiltWhileBooting::class];
        $this->refreshApplication();

        HoldsADiskBuiltWhileBooting::$held->put('a.txt', 'one');
        Storage::disk('s3')->copy('a.txt', 'b.txt');

        $this->assertNotSame(HoldsADiskBuiltWhileBooting::$held, Storage::disk('s3'));
        $this->assertSame(['PutObject', 'HeadObject', 'CopyObject'], $this->s3->operations(self::UPLOADS));
        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
        $this->assertSame([['moonrise' => 'disk-rebuilt', 'disk' => 's3', 'reason' => 'flysystem-settings-unreachable']], $this->lines());
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->log);

        return array_map(fn (string $line) => (array) json_decode($line, true), array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->log)))));
    }

    /** @return array<string, mixed> */
    private function diskOn(string $bucket): array
    {
        return ['driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'us-east-2', 'bucket' => $bucket, 'throw' => true, 'handler' => $this->s3->handler()];
    }
}
