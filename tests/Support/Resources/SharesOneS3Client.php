<?php

// Test provider: an app whose own s3 builder shares one S3 client between every s3 disk (on Moonrise's bucket and on
// another), and returns a plain FilesystemAdapter around Flysystem's S3 adapter instead of Laravel's AwsS3V3Adapter.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Aws\S3\S3Client;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as S3Adapter;
use League\Flysystem\Filesystem as Flysystem;

final class SharesOneS3Client extends ServiceProvider
{
    public static ?S3Client $client = null;

    public function boot(): void
    {
        $this->app['filesystem']->extend('s3', function ($app, array $config): FilesystemAdapter {
            SharesOneS3Client::$client ??= new S3Client(['region' => 'us-east-2', 'version' => 'latest', 'credentials' => ['key' => 'test', 'secret' => 'test'], 'handler' => $config['handler']]);
            $adapter = new S3Adapter(SharesOneS3Client::$client, $config['bucket']);

            return new FilesystemAdapter(new Flysystem($adapter, ['retain_visibility' => $config['retain_visibility'] ?? true]), $adapter, $config);
        });
    }
}
