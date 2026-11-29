<?php

// Feature tests for M6-D1's ACL-free uploads: a bucket-owner-enforced bucket refuses an upload that carries an ACL,
// and Flysystem always sends one, so every S3 disk on a Moonrise or attached bucket (the buckets MOONRISE_BUCKET_*
// names, the default s3 disk included) has the ACL removed from PutObject, CreateMultipartUpload and CopyObject before
// they are serialized, and copies without reading the source's ACL first. A disk on other storage keeps its ACL. The
// in-memory FakeS3 sees each request the SDK would send.

namespace Moonrise\Runtime\Tests\Feature\Resources;

use Illuminate\Support\Facades\Storage;
use Moonrise\Runtime\Tests\Support\Resources\FakeS3;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class AclFreeUploadsTest extends TestCase
{
    use SetsEnvironment;

    private const string UPLOADS = 'moonrise-t-uploads--123456789012-us-east-2-an';

    private const string EXPORTS = 'moonrise-t-exports--123456789012-us-east-2-an';

    private const string ELSEWHERE = 'someone-elses-bucket';

    private FakeS3 $s3;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.aws.region', 'us-east-2');
        $app['config']->set('filesystems.disks.s3', $this->diskOn(self::UPLOADS));
        $app['config']->set('filesystems.disks.elsewhere', $this->diskOn(self::ELSEWHERE));
    }

    protected function setUp(): void
    {
        $this->s3 = new FakeS3;
        // AWS_REGION as ECS and Lambda set it: the named disks take their region from it when they are registered, before
        // defineEnvironment runs (without it, the SDK would have read the developer's own ~/.aws/config).
        $this->setEnvironmentVariables(['AWS_REGION' => 'us-east-2', 'MOONRISE_BUCKET_UPLOADS' => self::UPLOADS, 'MOONRISE_BUCKET_EXPORTS' => self::EXPORTS]);

        parent::setUp();

        config()->set('filesystems.disks.exports', [...config('filesystems.disks.exports'), ...$this->inMemoryClient()]);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();

        parent::tearDown();
    }

    #[Test]
    #[TestWith(['s3', self::UPLOADS])]
    #[TestWith(['exports', self::EXPORTS])]
    public function a_put_sends_no_acl(string $disk, string $bucket): void
    {
        Storage::disk($disk)->put('reports/today.csv', 'a,b,c');

        $this->assertSame(['PutObject'], $this->s3->operations($bucket));
        $this->assertSame([], $this->s3->operationsWithAcl($bucket));
    }

    #[Test]
    #[TestWith(['s3', self::UPLOADS])]
    #[TestWith(['exports', self::EXPORTS])]
    public function a_stream_large_enough_to_go_multipart_sends_no_acl(string $disk, string $bucket): void
    {
        Storage::disk($disk)->writeStream('backups/big.bin', $this->streamOf(17 * 1024 * 1024));

        $this->assertContains('CreateMultipartUpload', $this->s3->operations($bucket));
        $this->assertContains('CompleteMultipartUpload', $this->s3->operations($bucket));
        $this->assertSame([], $this->s3->operationsWithAcl($bucket));
    }

    #[Test]
    #[TestWith(['s3', self::UPLOADS])]
    #[TestWith(['exports', self::EXPORTS])]
    public function a_copy_sends_no_acl_and_never_reads_one(string $disk, string $bucket): void
    {
        Storage::disk($disk)->put('a.txt', 'one');
        Storage::disk($disk)->copy('a.txt', 'b.txt');

        $this->assertContains('CopyObject', $this->s3->operations($bucket));
        $this->assertNotContains('GetObjectAcl', $this->s3->operations($bucket));
        $this->assertSame([], $this->s3->operationsWithAcl($bucket));
    }

    #[Test]
    public function an_explicit_visibility_is_dropped_too(): void
    {
        Storage::disk('s3')->put('avatar.png', 'png', 'public');

        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    #[Test]
    #[TestWith(['GrantRead'])]
    #[TestWith(['GrantFullControl'])]
    #[TestWith(['GrantReadACP'])]
    #[TestWith(['GrantWriteACP'])]
    public function a_grant_is_dropped_too(string $grant): void
    {
        Storage::disk('s3')->put('shared.txt', 'x', [$grant => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"']);
        Storage::disk('s3')->copy('shared.txt', 'copy.txt', [$grant => 'uri="http://acs.amazonaws.com/groups/global/AllUsers"']);

        $this->assertSame([], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    #[Test]
    public function a_disk_on_other_storage_keeps_its_acl(): void
    {
        Storage::disk('elsewhere')->put('a.txt', 'one');
        Storage::disk('elsewhere')->copy('a.txt', 'b.txt');

        $this->assertSame(['PutObject', 'CopyObject'], $this->s3->operationsWithAcl(self::ELSEWHERE));
        $this->assertContains('GetObjectAcl', $this->s3->operations(self::ELSEWHERE));
    }

    #[Test]
    public function a_moonrise_bucket_name_behind_another_endpoint_keeps_its_acl(): void
    {
        config()->set('filesystems.disks.lookalike', [...$this->diskOn(self::UPLOADS), 'endpoint' => 'https://example.r2.cloudflarestorage.com', 'use_path_style_endpoint' => true]);

        Storage::disk('lookalike')->put('a.txt', 'one');

        $this->assertSame(['PutObject'], $this->s3->operationsWithAcl(self::UPLOADS));
    }

    /** @return array<string, mixed> */
    private function diskOn(string $bucket): array
    {
        return ['driver' => 's3', 'region' => 'us-east-2', 'bucket' => $bucket, 'throw' => true, ...$this->inMemoryClient()];
    }

    /** @return array<string, mixed> static keys (so nothing looks for real credentials) and the in-memory handler */
    private function inMemoryClient(): array
    {
        return ['key' => 'test', 'secret' => 'test', 'handler' => $this->s3->handler()];
    }

    /** @return resource */
    private function streamOf(int $bytes): mixed
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, str_repeat('x', $bytes));
        rewind($stream);

        return $stream;
    }
}
