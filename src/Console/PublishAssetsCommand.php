<?php

// `php artisan moonrise:assets:publish`, the one-off task that runs the release's own image after prepare (M6-D13):
// it uploads every file Vite's public/build/manifest.json lists to the environment's assets bucket under build/,
// never overwriting a key, after checking every listed path (refusing the whole run, before any upload, on a path
// outside public/build, a symlink, a dotfile or a PHP file). The operator reads its one result line:
//   {"moonrise":"assets-publish","outcome":"published","manifestSha256":"...","uploaded":12,"present":3}
//   {"moonrise":"assets-publish","outcome":"refused","reason":"..."}                         exit 78
//   {"moonrise":"assets-publish","outcome":"failed","key":"build/...","status":403,"code":"AccessDenied","uploaded":2,"present":0}   exit 1
// (status and code are null when S3 was never reached; 412 ExistingObjectDiffers when the key holds another file).

namespace Moonrise\Runtime\Console;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Core\Exception\Http\HttpException;
use Illuminate\Console\Command;
use Moonrise\Runtime\Assets\AssetBucket;
use Moonrise\Runtime\Assets\Exceptions\AssetsRefused;
use Moonrise\Runtime\Assets\Exceptions\ExistingAssetDiffers;
use Moonrise\Runtime\Assets\ViteManifest;
use Moonrise\Runtime\Aws\Exceptions\RoleCredentialsMissing;
use Moonrise\Runtime\Logging\LogLine;

final class PublishAssetsCommand extends Command
{
    /** EX_CONFIG: nothing was uploaded, because the build or the task's settings cannot be published safely. */
    public const int EXIT_REFUSED = 78;

    protected $signature = 'moonrise:assets:publish';

    protected $description = 'Publish the Vite build in public/build to the environment\'s assets bucket, never overwriting a key';

    private int $uploaded = 0;

    private int $present = 0;

    public function handle(LogLine $log): int
    {
        $this->uploaded = $this->present = 0;

        try {
            $manifest = ViteManifest::read($this->laravel->publicPath('build'));
            $bucket = $this->laravel->make(AssetBucket::class);
        } catch (AssetsRefused|RoleCredentialsMissing $refused) {
            $this->error($refused->getMessage());
            $log->write('assets-publish', ['outcome' => 'refused', 'reason' => $refused->getMessage()]);

            return self::EXIT_REFUSED;
        }

        return $this->publish($manifest, $bucket, $log);
    }

    private function publish(ViteManifest $manifest, AssetBucket $bucket, LogLine $log): int
    {
        foreach ($manifest->files as $file) {
            try {
                $bucket->putIfAbsent($file, (string) file_get_contents($this->laravel->publicPath('build/'.$file))) ? $this->uploaded++ : $this->present++;
            } catch (AwsException|ExistingAssetDiffers $exception) {
                return $this->failed($log, AssetBucket::PREFIX.$file, $exception);
            }
        }

        $log->write('assets-publish', ['outcome' => 'published', 'manifestSha256' => $manifest->sha256, 'uploaded' => $this->uploaded, 'present' => $this->present]);

        return self::SUCCESS;
    }

    private function failed(LogLine $log, string $key, AwsException|ExistingAssetDiffers $exception): int
    {
        [$status, $code] = match (true) {
            $exception instanceof ExistingAssetDiffers => [412, ExistingAssetDiffers::CODE],
            $exception instanceof HttpException => [$exception->getResponse()->getStatusCode(), $exception->getAwsCode()],
            default => [null, null],
        };
        $this->error("Moonrise: {$key} was not published (".($status ?? 'S3 unreachable').' '.($code ?? '').').');
        $log->write('assets-publish', ['outcome' => 'failed', 'key' => $key, 'status' => $status, 'code' => $code, 'uploaded' => $this->uploaded, 'present' => $this->present]);

        return self::FAILURE;
    }
}
