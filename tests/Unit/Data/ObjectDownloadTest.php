<?php

// Unit tests for ObjectDownload (R90, R11): the dump comes down from the transfer bucket with the task's role to a
// file, resuming with Range after a cut stream or a dropped connection so the file is identical, starting over when an
// answer ignores the Range, and refusing in words when free space is short, the size or SHA-256 differs, the role may
// not read it, or the stream keeps being cut.

namespace Moonrise\Runtime\Tests\Unit\Data;

use AsyncAws\S3\S3Client;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use Moonrise\Runtime\Data\ObjectDownload;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ObjectDownloadTest extends TestCase
{
    private const string BUCKET = 'moonrise-t-transfer-123456789012-us-east-2-an';

    private const string KEY = 'data-moves/01JF0000000000000000000000/dump.sql.gz';

    private string $directory;

    private string $path;

    private string $bytes;

    /** @var list<array{url: string, range: ?string}> */
    private array $requests = [];

    /** @var list<int> seconds paused between attempts */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-object-download-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->path = $this->directory.'/dump.sql.gz';
        $this->bytes = random_bytes(300_000);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    #[Test]
    public function it_downloads_the_object_with_the_task_role_and_returns_its_sha256(): void
    {
        $download = $this->download([$this->whole($this->bytes)]);

        $written = $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));

        $this->assertSame([strlen($this->bytes), hash('sha256', $this->bytes)], $written);
        $this->assertSame($this->bytes, file_get_contents($this->path));
        $this->assertSame([null], array_column($this->requests, 'range'));
        $this->assertStringEndsWith(self::BUCKET.'.s3.us-east-2.amazonaws.com/'.self::KEY, $this->requests[0]['url']);
    }

    #[Test]
    public function it_resumes_with_range_after_a_cut_stream_to_an_identical_file(): void
    {
        $cutAt = 120_000;
        $download = $this->download([
            new MockResponse([substr($this->bytes, 0, 60_000), substr($this->bytes, 60_000, $cutAt - 60_000), new RuntimeException('Connection reset by peer')], ['http_code' => 200]),
            $this->rest($cutAt),
        ]);

        [, $sha256] = $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));

        $this->assertSame($this->bytes, file_get_contents($this->path));
        $this->assertSame(hash('sha256', $this->bytes), $sha256, 'the hash carries on across the resume');
        $this->assertSame([null, "bytes={$cutAt}-"], array_column($this->requests, 'range'));
        $this->assertSame([1], $this->pauses);
    }

    #[Test]
    public function it_resumes_after_a_dropped_connection(): void
    {
        $download = $this->download([
            new MockResponse([substr($this->bytes, 0, 1000), new RuntimeException('Connection reset by peer')], ['http_code' => 200]),
            new MockResponse('', ['error' => 'Could not resolve host: '.self::BUCKET.'.s3.us-east-2.amazonaws.com']),
            $this->rest(1000),
        ]);

        $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));

        $this->assertSame($this->bytes, file_get_contents($this->path));
        $this->assertSame([null, 'bytes=1000-', 'bytes=1000-'], array_column($this->requests, 'range'));
        $this->assertSame([1, 2], $this->pauses);
    }

    #[Test]
    public function it_starts_over_when_an_answer_ignores_the_range(): void
    {
        $download = $this->download([
            new MockResponse([substr($this->bytes, 0, 5000), new RuntimeException('Connection reset by peer')], ['http_code' => 200]),
            $this->whole($this->bytes),
        ]);

        [, $sha256] = $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));

        $this->assertSame($this->bytes, file_get_contents($this->path));
        $this->assertSame(hash('sha256', $this->bytes), $sha256);
    }

    /**
     * R15: on route B the dump reported neither; the size comes from S3's first answer, the hash is only computed.
     * (A cut after the size is known resumes as above; Symfony's mock cannot cut a body whose length it states.)
     */
    #[Test]
    public function without_a_reported_size_or_sha256_it_takes_the_size_s3_states(): void
    {
        $download = $this->download([
            new MockResponse('', ['error' => 'Connection reset by peer']),
            $this->whole($this->bytes),
        ]);

        $written = $download->download(self::BUCKET, self::KEY, $this->path, null, null);

        $this->assertSame([strlen($this->bytes), hash('sha256', $this->bytes)], $written);
        $this->assertSame($this->bytes, file_get_contents($this->path));
        $this->assertSame([null, null], array_column($this->requests, 'range'), 'nothing written yet, so no Range');
    }

    #[Test]
    public function without_a_reported_size_short_free_space_is_refused_before_a_byte_is_written(): void
    {
        $download = $this->download([$this->whole($this->bytes)], freeBytes: 1000);

        try {
            $download->download(self::BUCKET, self::KEY, $this->path, null, null);
            $this->fail('a short disk is refused');
        } catch (DataLoadRefused $refused) {
            $this->assertSame(sprintf('the task has too little free space for the copy: 1000 bytes free, %d needed', strlen($this->bytes) + ObjectDownload::HEADROOM_BYTES), $refused->getMessage());
        }

        $this->assertSame(0, filesize($this->path));
    }

    #[Test]
    public function without_a_reported_size_an_answer_that_states_none_is_refused(): void
    {
        $download = $this->download([new MockResponse($this->bytes, ['http_code' => 200])]);

        $this->expectExceptionObject(new DataLoadRefused('the bucket did not say how large the copy is'));

        $download->download(self::BUCKET, self::KEY, $this->path, null, null);
    }

    #[Test]
    public function it_refuses_when_free_space_is_short_before_any_request(): void
    {
        $download = $this->download([$this->whole($this->bytes)], freeBytes: strlen($this->bytes) + ObjectDownload::HEADROOM_BYTES - 1);

        try {
            $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
            $this->fail('a short disk is refused');
        } catch (DataLoadRefused $refused) {
            $this->assertStringStartsWith('the task has too little free space for the copy: ', $refused->getMessage());
        }

        $this->assertSame([], $this->requests);
        $this->assertFileDoesNotExist($this->path);
    }

    #[Test]
    public function it_refuses_an_object_of_another_size_from_its_headers(): void
    {
        $download = $this->download([$this->whole('0123456789')]);

        $this->expectExceptionObject(new DataLoadRefused('the copy in the bucket is 10 bytes, not the 300000 expected'));

        $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
    }

    #[Test]
    public function it_refuses_a_body_longer_than_expected(): void
    {
        $download = $this->download([new MockResponse($this->bytes.'more', ['http_code' => 200])]);

        $this->expectExceptionObject(new DataLoadRefused('the copy in the bucket is larger than the 300000 bytes expected'));

        $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
    }

    #[Test]
    public function it_refuses_a_sha256_that_differs(): void
    {
        $download = $this->download([$this->whole($this->bytes)]);

        $this->expectExceptionObject(new DataLoadRefused('the copy\'s SHA-256 is not the one the dump reported'));

        $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), str_repeat('0', 64));
    }

    #[Test]
    public function a_refused_read_is_said_in_words_without_awss_own_message(): void
    {
        $download = $this->download([new MockResponse('<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>', ['http_code' => 403, 'response_headers' => ['content-type' => 'application/xml']])]);

        try {
            $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
            $this->fail('a 403 is refused');
        } catch (DataLoadRefused $refused) {
            $this->assertSame('the task\'s role may not read the copy (HTTP 403)', $refused->getMessage());
            $this->assertNull($refused->getPrevious());
        }
    }

    #[Test]
    public function a_missing_copy_is_said_in_words(): void
    {
        $download = $this->download([new MockResponse('<?xml version="1.0"?><Error><Code>NoSuchKey</Code><Message>The specified key does not exist.</Message></Error>', ['http_code' => 404, 'response_headers' => ['content-type' => 'application/xml']])]);

        $this->expectExceptionObject(new DataLoadRefused('the copy is not in the bucket (HTTP 404)'));

        $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
    }

    #[Test]
    public function it_gives_up_after_the_connection_drops_again_and_again(): void
    {
        $download = $this->download(array_fill(0, 5, new MockResponse('', ['error' => 'Operation timed out'])));

        try {
            $download->download(self::BUCKET, self::KEY, $this->path, strlen($this->bytes), hash('sha256', $this->bytes));
            $this->fail('it gives up');
        } catch (DataLoadRefused $refused) {
            $this->assertSame('the download was cut 5 times in a row, at 0 of 300000 bytes', $refused->getMessage());
            $this->assertNull($refused->getPrevious());
        }

        $this->assertSame([1, 2, 4, 8], $this->pauses);
        $this->assertCount(5, $this->requests);
    }

    /**
     * A cut answer carries no Content-Length here: Symfony's mock reports a promised length it does not deliver as an
     * error before the first byte, where a real cut comes after them.
     *
     * @param  list<MockResponse>  $responses
     */
    private function download(array $responses, float $freeBytes = 1e15): ObjectDownload
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $range = $options['normalized_headers']['range'][0] ?? null;
            $this->requests[] = ['url' => $method.' '.$url, 'range' => $range === null ? null : trim(explode(':', $range, 2)[1])];

            return array_shift($responses) ?? throw new RuntimeException('no response left');
        });

        return new ObjectDownload(
            new S3Client(['region' => 'us-east-2', 'accessKeyId' => 'test', 'accessKeySecret' => 'test'], httpClient: $http),
            freeBytes: fn (string $directory): float => $freeBytes,
            pause: function (int $seconds): void {
                $this->pauses[] = $seconds;
            },
        );
    }

    private function whole(string $bytes): MockResponse
    {
        return new MockResponse($bytes, ['http_code' => 200, 'response_headers' => ['content-length' => (string) strlen($bytes)]]);
    }

    private function rest(int $from): MockResponse
    {
        return new MockResponse(substr($this->bytes, $from), ['http_code' => 206, 'response_headers' => [
            'content-length' => (string) (strlen($this->bytes) - $from),
            'content-range' => sprintf('bytes %d-%d/%d', $from, strlen($this->bytes) - 1, strlen($this->bytes)),
        ]]);
    }
}
