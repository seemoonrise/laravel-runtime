<?php

// Feature tests for `moonrise:assets:publish` (M6-D13): the files Vite's public/build/manifest.json lists go to the
// environment's assets bucket under build/, each with its SHA-256 checksum, Cache-Control immutable and
// If-None-Match: *, signed with the task role; an existing key is never overwritten; anything that could leak (a path
// outside public/build, a symlink, a dotfile, a PHP file) refuses the whole run before any upload; and the result
// line carries the manifest's checksum. The fake AWS server answers S3 as S3 does (412 on an existing key, 400 on a
// wrong checksum).

namespace Moonrise\Runtime\Tests\Feature\Console;

use Moonrise\Runtime\Console\PublishAssetsCommand;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\FakeAws\FakeAwsServer;
use Moonrise\Runtime\Tests\Support\SetsEnvironment;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class PublishAssetsCommandTest extends TestCase
{
    use SetsEnvironment;

    private const string BUCKET = 'moonrise-t-assets--123456789012-us-east-2-an';

    private string $directory;

    private FakeAwsServer $aws;

    /** @var resource */
    private mixed $log;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('moonrise.aws.region', 'us-east-2');
        $app['config']->set('moonrise.assets.bucket', self::BUCKET);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/moonrise-assets-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/public/build/assets', 0777, true);
        mkdir($this->directory.'/aws');
        $this->app->usePublicPath($this->directory.'/public');

        $this->aws = FakeAwsServer::start($this->directory.'/aws');
        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', false);
        $this->setEnvironment('AWS_CONTAINER_CREDENTIALS_FULL_URI', $this->aws->url('/creds'));
        $this->setEnvironment('AWS_ENDPOINT_URL', $this->aws->url());
        $this->setEnvironment('AWS_ACCESS_KEY_ID', 'AKIAAPPOWNKEYS');
        $this->setEnvironment('AWS_SECRET_ACCESS_KEY', 'app-own-secret');

        $this->log = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->log));
    }

    protected function tearDown(): void
    {
        $this->aws->stop();
        $this->restoreEnvironment();
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    #[Test]
    public function every_listed_file_is_uploaded_under_build_with_its_checksum_and_immutable_caching(): void
    {
        $manifest = $this->build([
            'assets/app-4f2a1c.js' => 'console.log("app")',
            'assets/app-9b8e7d.css' => 'body{margin:0}',
            'assets/logo-1a2b3c.svg' => '<svg/>',
        ], ['resources/js/app.js' => ['file' => 'assets/app-4f2a1c.js', 'isEntry' => true, 'css' => ['assets/app-9b8e7d.css'], 'assets' => ['assets/logo-1a2b3c.svg']]]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(0);

        $puts = $this->puts();
        $this->assertSame(['build/assets/app-4f2a1c.js', 'build/assets/app-9b8e7d.css', 'build/assets/logo-1a2b3c.svg'], array_column($puts, 'key'));
        $this->assertSame([self::BUCKET], array_values(array_unique(array_column($puts, 'bucket'))));
        $this->assertSame(['stored'], array_values(array_unique(array_column($puts, 'outcome'))));
        $this->assertSame(['ASIAFAKEROLE'], array_values(array_unique(array_column($puts, 'signedWith'))));

        $js = $puts[0]['headers'];
        $this->assertSame('*', $js['if-none-match']);
        $this->assertSame('public, max-age=31536000, immutable', $js['cache-control']);
        $this->assertSame('text/javascript', $js['content-type']);
        $this->assertSame(base64_encode(hash('sha256', 'console.log("app")', true)), $js['x-amz-checksum-sha256']);
        $this->assertArrayNotHasKey('x-amz-acl', $js);
        $this->assertSame('text/css', $puts[1]['headers']['content-type']);
        $this->assertSame('image/svg+xml', $puts[2]['headers']['content-type']);

        $this->assertSame(
            ['moonrise' => 'assets-publish', 'outcome' => 'published', 'manifestSha256' => hash('sha256', $manifest), 'uploaded' => 3, 'present' => 0],
            $this->resultLine(),
        );
    }

    #[Test]
    public function an_existing_key_holding_the_same_file_counts_as_present(): void
    {
        $this->aws->putObjects([self::BUCKET.'/build/assets/app-4f2a1c.js' => 'console.log("app")']);
        $this->build(['assets/app-4f2a1c.js' => 'console.log("app")'], ['resources/js/app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(0);

        $this->assertSame(['precondition-failed'], array_column($this->puts(), 'outcome'));
        $this->assertSame(['published', 0, 1], [$this->resultLine()['outcome'], $this->resultLine()['uploaded'], $this->resultLine()['present']]);
    }

    #[Test]
    public function an_existing_key_holding_another_file_fails_the_run_and_is_never_overwritten(): void
    {
        $this->aws->putObjects([self::BUCKET.'/build/assets/app.js' => 'the previous release']);
        $this->build(['assets/app.js' => 'this release'], ['resources/js/app.js' => ['file' => 'assets/app.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(1);

        $this->assertSame('the previous release', $this->aws->objects()[self::BUCKET.'/build/assets/app.js']['body']);
        $line = $this->resultLine();
        $this->assertSame(['failed', 'build/assets/app.js', 'ExistingObjectDiffers'], [$line['outcome'], $line['key'], $line['code']]);
    }

    #[Test]
    public function an_existing_key_that_cannot_be_checked_fails_the_run(): void
    {
        $this->aws->putObjects([self::BUCKET.'/build/assets/app-4f2a1c.js' => 'console.log("app")']);
        $this->aws->denyBuckets([self::BUCKET], ['HeadObject']);
        $this->build(['assets/app-4f2a1c.js' => 'console.log("app")'], ['resources/js/app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(1);

        $this->assertSame(['failed', 'build/assets/app-4f2a1c.js', 403], [$this->resultLine()['outcome'], $this->resultLine()['key'], $this->resultLine()['status']]);
    }

    #[Test]
    public function publishing_the_same_build_again_uploads_nothing_new(): void
    {
        $this->build(['assets/app-4f2a1c.js' => 'console.log("app")'], ['resources/js/app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(0);
        $this->artisan('moonrise:assets:publish')->assertExitCode(0);

        $this->assertSame(['stored', 'precondition-failed'], array_column($this->puts(), 'outcome'));
        $this->assertSame(['published', 0, 1], [$this->resultLine()['outcome'], $this->resultLine()['uploaded'], $this->resultLine()['present']]);
    }

    #[Test]
    public function files_the_manifest_does_not_list_are_never_uploaded(): void
    {
        $this->build(['assets/app-4f2a1c.js' => 'app', 'assets/app-4f2a1c.js.map' => '{}', 'stray.txt' => 'x'], ['resources/js/app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(0);

        $this->assertSame(['build/assets/app-4f2a1c.js'], array_column($this->puts(), 'key'));
    }

    #[Test]
    #[TestWith(['assets/.env', '[assets/.env], which is a dotfile'])]
    #[TestWith(['.vite/manifest.json', '[.vite], which is a dotfile'])]
    #[TestWith(['.gitignore', '[.gitignore], which is a dotfile'])]
    #[TestWith(['assets/shell.php', '[assets/shell.php], which is a PHP file'])]
    #[TestWith(['vendor/x/backdoor.phtml', '[vendor/x/backdoor.phtml], which is a PHP file'])]
    public function an_unlisted_file_that_should_never_be_built_refuses_the_whole_run(string $path, string $reason): void
    {
        $this->build(['assets/app-4f2a1c.js' => 'app', $path => 'unexpected'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString($reason, $this->resultLine()['reason']);
    }

    #[Test]
    public function an_unlisted_symlink_refuses_the_whole_run(): void
    {
        file_put_contents($this->directory.'/secret.txt', 'secret');
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);
        symlink($this->directory.'/secret.txt', $this->directory.'/public/build/assets/extra.js');

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('[assets/extra.js], which is a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    public function an_unlisted_symlinked_directory_refuses_the_whole_run(): void
    {
        mkdir($this->directory.'/elsewhere');
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);
        symlink($this->directory.'/elsewhere', $this->directory.'/public/build/linked');

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertStringContainsString('[linked], which is a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    public function a_file_listed_twice_is_uploaded_once(): void
    {
        $this->build(['assets/shared-77aa.js' => 'shared', 'assets/a-1.js' => 'a'], [
            'a.js' => ['file' => 'assets/a-1.js', 'imports' => ['_shared.js']],
            '_shared.js' => ['file' => 'assets/shared-77aa.js'],
            'b.css' => ['file' => 'assets/shared-77aa.js'],
        ]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(0);

        $this->assertSame(['build/assets/a-1.js', 'build/assets/shared-77aa.js'], array_column($this->puts(), 'key'));
    }

    #[Test]
    #[TestWith(['../../.env', 'outside public/build'])]
    #[TestWith(['/etc/passwd', 'outside public/build'])]
    #[TestWith(['assets/../../index.php', 'outside public/build'])]
    #[TestWith(['assets/.env', 'a dotfile'])]
    #[TestWith(['.vite/manifest.json', 'a dotfile'])]
    #[TestWith(['assets/shell.php', 'a PHP file'])]
    #[TestWith(['assets/shell.PHTML', 'a PHP file'])]
    #[TestWith(['assets/missing-123.js', 'missing'])]
    public function a_listed_path_that_could_leak_refuses_the_whole_run(string $path, string $reason): void
    {
        file_put_contents($this->directory.'/public/index.php', '<?php');
        file_put_contents($this->directory.'/public/build/assets/.env', 'APP_KEY=secret');
        file_put_contents($this->directory.'/public/build/assets/shell.php', '<?php');
        file_put_contents($this->directory.'/public/build/assets/shell.PHTML', '<?php');
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js'], 'bad' => ['file' => $path]]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertSame('refused', $this->resultLine()['outcome']);
        $this->assertStringContainsString($reason, $this->resultLine()['reason']);
    }

    #[Test]
    public function a_symlinked_file_refuses_the_whole_run(): void
    {
        file_put_contents($this->directory.'/secret.txt', 'secret');
        symlink($this->directory.'/secret.txt', $this->directory.'/public/build/assets/app-4f2a1c.js');
        $this->build([], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    public function a_symlinked_directory_refuses_the_whole_run(): void
    {
        mkdir($this->directory.'/elsewhere');
        file_put_contents($this->directory.'/elsewhere/app.js', 'app');
        symlink($this->directory.'/elsewhere', $this->directory.'/public/build/linked');
        $this->build([], ['app.js' => ['file' => 'linked/app.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    public function a_symlinked_build_directory_refuses_the_whole_run(): void
    {
        rename($this->directory.'/public/build', $this->directory.'/real-build');
        symlink($this->directory.'/real-build', $this->directory.'/public/build');
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('is a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    public function a_symlinked_public_directory_refuses_the_whole_run(): void
    {
        rename($this->directory.'/public', $this->directory.'/private');
        symlink($this->directory.'/private', $this->directory.'/public');
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('a symlink', $this->resultLine()['reason']);
    }

    #[Test]
    #[TestWith(['{"app.js": ', 'not a Vite manifest'])]
    #[TestWith(['["assets/app.js"]', 'not a Vite manifest'])]
    #[TestWith(['{"app.js": {"css": ["assets/app.css"]}}', 'not a Vite manifest'])]
    #[TestWith(['{"app.js": {"file": "assets/app.js", "css": "assets/app.css"}}', 'not a Vite manifest'])]
    public function a_manifest_that_cannot_be_read_refuses_the_run(string $manifest, string $reason): void
    {
        file_put_contents($this->directory.'/public/build/manifest.json', $manifest);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString($reason, $this->resultLine()['reason']);
    }

    #[Test]
    public function a_build_without_a_manifest_refuses_the_run(): void
    {
        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertStringContainsString('public/build/manifest.json', $this->resultLine()['reason']);
    }

    #[Test]
    public function a_task_without_an_assets_bucket_refuses_the_run(): void
    {
        config()->set('moonrise.assets.bucket', null);
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(PublishAssetsCommand::EXIT_REFUSED);

        $this->assertSame([], $this->aws->requests('s3'));
        $this->assertStringContainsString('MOONRISE_ASSETS_BUCKET', $this->resultLine()['reason']);
    }

    #[Test]
    public function an_upload_s3_refuses_fails_the_run_and_names_the_key(): void
    {
        $this->aws->denyBuckets([self::BUCKET]);
        $this->build(['assets/app-4f2a1c.js' => 'app'], ['app.js' => ['file' => 'assets/app-4f2a1c.js']]);

        $this->artisan('moonrise:assets:publish')->assertExitCode(1);

        $line = $this->resultLine();
        $this->assertSame(['failed', 'build/assets/app-4f2a1c.js', 403], [$line['outcome'], $line['key'], $line['status']]);
        $this->assertSame(0, $line['uploaded']);
    }

    /**
     * Writes public/build: the files, and the manifest listing them. Returns the manifest's bytes.
     *
     * @param  array<string, string>  $files  path under public/build => content
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function build(array $files, array $entries): string
    {
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->directory.'/public/build/'.$path), 0777, true);
            file_put_contents($this->directory.'/public/build/'.$path, $content);
        }

        $manifest = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        file_put_contents($this->directory.'/public/build/manifest.json', $manifest);

        return $manifest;
    }

    /** @return list<array<string, mixed>> */
    private function puts(): array
    {
        return array_values(array_filter($this->aws->requests('s3'), fn (array $request) => $request['operation'] === 'PutObject'));
    }

    /** @return array<string, mixed> */
    private function resultLine(): array
    {
        rewind($this->log);
        $lines = array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->log))));

        return (array) json_decode((string) end($lines), true);
    }
}
