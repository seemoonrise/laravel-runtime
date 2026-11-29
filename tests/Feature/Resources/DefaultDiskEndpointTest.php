<?php

// R-S3E-1 (M6 Gate A, 2026-11-05): proves which values of the default disk's other names (AWS_ENDPOINT, AWS_URL,
// AWS_USE_PATH_STYLE_ENDPOINT) make Laravel's stock s3 disk talk to S3 itself in the environment's region, virtual-hosted,
// for an account-regional bucket name. The disk is Laravel's own (the framework's stock config/filesystems.php, read
// from the vendored framework, its env() calls answered by the environment a workload gets), the client the vendored
// aws-sdk-php builds, and the request is the one it would send, caught by a terminal handler: no network.

namespace Moonrise\Runtime\Tests\Feature\Resources;

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;

final class DefaultDiskEndpointTest extends TestCase
{
    use SetsEnvironment;

    /** An account-regional managed bucket's name, as the bucket module makes it (M6-D3). */
    private const string BUCKET = 'moonrise-ab12cd-files-424242424242-us-east-2-an';

    private const string S3_HOST = self::BUCKET.'.s3.us-east-2.amazonaws.com';

    /** The default disk's names besides AWS_BUCKET that Laravel's stock s3 disk reads. */
    private const array OTHER_NAMES = ['AWS_URL', 'AWS_ENDPOINT', 'AWS_USE_PATH_STYLE_ENDPOINT'];

    /** @var list<array{operation: string, uri: string, acl: bool}> */
    private array $sent = [];

    protected function setUp(): void
    {
        // What a workload using the managed default bucket gets: AWS_BUCKET from the compiler, AWS_DEFAULT_REGION from
        // the compiler on a container (Lambda sets it itself), and the bucket's named binding.
        $this->setEnvironmentVariables(['AWS_BUCKET' => self::BUCKET, 'AWS_DEFAULT_REGION' => 'us-east-2', 'AWS_REGION' => 'us-east-2', 'MOONRISE_BUCKET_FILES' => self::BUCKET]);

        foreach (self::OTHER_NAMES as $name) {
            $this->setEnvironment($name, false);
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();

        parent::tearDown();
    }

    #[Test]
    public function with_the_other_names_unset_the_stock_disk_talks_to_s3_in_the_region_virtual_hosted_and_sends_no_acl(): void
    {
        $disk = $this->stockDisk();

        $disk->put('probe/one.txt', 'one');
        $disk->copy('probe/one.txt', 'probe/two.txt');

        $this->assertSame([
            ['operation' => 'PutObject', 'uri' => 'https://'.self::S3_HOST.'/probe/one.txt', 'acl' => false],
            ['operation' => 'HeadObject', 'uri' => 'https://'.self::S3_HOST.'/probe/one.txt', 'acl' => false],
            ['operation' => 'CopyObject', 'uri' => 'https://'.self::S3_HOST.'/probe/two.txt', 'acl' => false],
        ], $this->sent, 'No GetObjectAcl and no ACL header: the runtime counts the disk as a Moonrise bucket.');
        $this->assertSame('https://'.self::S3_HOST.'/probe/one.txt', $disk->url('probe/one.txt'));
        $this->assertSame(self::S3_HOST, parse_url($disk->temporaryUrl('probe/one.txt', now()->addMinutes(5)), PHP_URL_HOST));
    }

    /**
     * The live finding: the fixture's planted values (an app moving in from Laravel Cloud with R2 settings carries real
     * ones) send every request to their host, and with an endpoint set the runtime treats the disk as other storage.
     */
    #[Test]
    public function the_apps_own_values_send_the_default_disk_to_their_host_instead(): void
    {
        $this->setEnvironmentVariables(['AWS_URL' => 'https://files.fixture.invalid', 'AWS_ENDPOINT' => 'https://s3.fixture.invalid', 'AWS_USE_PATH_STYLE_ENDPOINT' => 'false']);

        $disk = $this->stockDisk();
        $disk->put('probe/one.txt', 'one');

        $this->assertSame([['operation' => 'PutObject', 'uri' => 'https://'.self::BUCKET.'.s3.fixture.invalid/probe/one.txt', 'acl' => true]], $this->sent);
        $this->assertSame('https://files.fixture.invalid/probe/one.txt', $disk->url('probe/one.txt'));
    }

    /**
     * Option (a), rejected: Laravel's env() gives the empty string, not null. An empty AWS_USE_PATH_STYLE_ENDPOINT
     * stops the SDK building the client at all, and an empty AWS_URL makes every Storage::url() a bare path (the SDK
     * itself takes an empty endpoint as none).
     */
    #[Test]
    public function empty_strings_break_the_stock_disk(): void
    {
        $this->setEnvironmentVariables(array_fill_keys(self::OTHER_NAMES, ''));

        try {
            $this->stockDisk();
            $this->fail('An empty AWS_USE_PATH_STYLE_ENDPOINT built the disk.');
        } catch (\InvalidArgumentException $refused) {
            $this->assertStringContainsString('Invalid configuration value provided for "use_path_style_endpoint". Expected bool, but got string(0) ""', $refused->getMessage());
        }

        $this->setEnvironment('AWS_USE_PATH_STYLE_ENDPOINT', false);
        $disk = $this->stockDisk('default-disk-probe-2');
        $disk->put('probe/one.txt', 'one');

        $this->assertSame([['operation' => 'PutObject', 'uri' => 'https://'.self::S3_HOST.'/probe/one.txt', 'acl' => false]], $this->sent);
        $this->assertSame('/probe/one.txt', $disk->url('probe/one.txt'), 'No host at all.');
    }

    /**
     * Option (b), rejected: the regional endpoint and the bucket's virtual-hosted URL reach the right host, but any
     * endpoint makes the runtime treat the disk as other storage (AclFreeDisks), so the put carries an ACL, which a
     * bucket with ACLs disabled refuses.
     */
    #[Test]
    public function an_explicit_regional_endpoint_reaches_s3_but_the_disk_then_sends_an_acl(): void
    {
        $this->setEnvironmentVariables(['AWS_ENDPOINT' => 'https://s3.us-east-2.amazonaws.com', 'AWS_URL' => 'https://'.self::S3_HOST, 'AWS_USE_PATH_STYLE_ENDPOINT' => 'false']);

        $disk = $this->stockDisk();
        $disk->put('probe/one.txt', 'one');

        $this->assertSame([['operation' => 'PutObject', 'uri' => 'https://'.self::S3_HOST.'/probe/one.txt', 'acl' => true]], $this->sent);
    }

    /**
     * Laravel's stock s3 disk, read from the vendored framework's own config/filesystems.php now, so its env() calls
     * see this test's environment, with static keys (nothing looks for real credentials) and the catching handler.
     */
    private function stockDisk(string $name = 'default-disk-probe'): FilesystemAdapter
    {
        $stock = (require dirname(__DIR__, 3).'/vendor/laravel/framework/config/filesystems.php')['disks']['s3'];

        config()->set("filesystems.disks.{$name}", [...$stock, 'key' => 'test', 'secret' => 'test', 'throw' => true, 'handler' => $this->handler()]);

        return Storage::disk($name);
    }

    private function handler(): \Closure
    {
        return function (CommandInterface $command, RequestInterface $request): PromiseInterface {
            $acl = array_filter(array_keys(array_change_key_case($request->getHeaders(), CASE_LOWER)), fn (string $name): bool => $name === 'x-amz-acl' || str_starts_with($name, 'x-amz-grant-')) !== [];
            $this->sent[] = ['operation' => $command->getName(), 'uri' => (string) $request->getUri(), 'acl' => $acl];

            return Create::promiseFor(new Result(match ($command->getName()) {
                'HeadObject' => ['ContentLength' => 3],
                'GetObjectAcl' => ['Grants' => [], 'Owner' => ['ID' => 'owner']],
                default => ['ETag' => '"etag"'],
            }));
        };
    }
}
