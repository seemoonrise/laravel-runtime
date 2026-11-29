<?php

// The environment's assets bucket (M6-D13), written with the task role only (an app's own AWS keys never sign it).
// Each file goes to build/{path} with its SHA-256 checksum (S3 refuses a body that does not match),
// Cache-Control immutable, its content type and If-None-Match: *, so an existing key is never overwritten: S3 answers
// 412, and the file counts as already published only when the stored object's checksum is the same file's.

namespace Moonrise\Runtime\Assets;

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\S3Client;
use Illuminate\Contracts\Config\Repository as Config;
use Moonrise\Runtime\Assets\Exceptions\AssetsRefused;
use Moonrise\Runtime\Assets\Exceptions\ExistingAssetDiffers;
use Moonrise\Runtime\Aws\RoleCredentials;

final readonly class AssetBucket
{
    public const string PREFIX = 'build/';

    public const string CACHE_CONTROL = 'public, max-age=31536000, immutable';

    private const int PRECONDITION_FAILED = 412;

    private const array CONTENT_TYPES = [
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'map' => 'application/json',
        'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject', 'wasm' => 'application/wasm', 'txt' => 'text/plain', 'mp4' => 'video/mp4',
        'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'pdf' => 'application/pdf',
    ];

    public function __construct(
        private S3Client $s3,
        private string $bucket,
    ) {}

    /** The bucket MOONRISE_ASSETS_BUCKET names, signed with the task role's credentials. */
    public static function fromConfig(Config $config): self
    {
        $bucket = $config->get('moonrise.assets.bucket');

        if (! is_string($bucket) || $bucket === '') {
            throw AssetsRefused::noBucket();
        }

        return new self(new S3Client(['region' => $config->get('moonrise.aws.region')], RoleCredentials::forContainer(getenv())), $bucket);
    }

    /**
     * @return bool true when uploaded, false when the key already holds this file
     *
     * @throws ExistingAssetDiffers when the key holds another file (or one whose checksum S3 does not have)
     */
    public function putIfAbsent(string $path, string $contents): bool
    {
        $checksum = base64_encode(hash('sha256', $contents, true));

        try {
            $this->s3->putObject([
                'Bucket' => $this->bucket,
                'Key' => self::PREFIX.$path,
                'Body' => $contents,
                'ChecksumSHA256' => $checksum,
                'CacheControl' => self::CACHE_CONTROL,
                'ContentType' => self::contentType($path),
                'IfNoneMatch' => '*',
            ])->resolve();
        } catch (HttpException $exception) {
            return $exception->getResponse()->getStatusCode() === self::PRECONDITION_FAILED ? $this->alreadyHolds($path, $checksum) : throw $exception;
        }

        return true;
    }

    private function alreadyHolds(string $path, string $checksum): bool
    {
        $stored = $this->s3->headObject(['Bucket' => $this->bucket, 'Key' => self::PREFIX.$path, 'ChecksumMode' => 'ENABLED'])->getChecksumSha256();

        return $stored !== null && hash_equals($stored, $checksum) ? false : throw ExistingAssetDiffers::at(self::PREFIX.$path);
    }

    private static function contentType(string $path): string
    {
        return self::CONTENT_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
