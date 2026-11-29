<?php

// Feature tests for how an app's own config/moonrise.php meets the package's defaults (M6.5 lane P). The app's values
// are laid over the defaults at every level of string-keyed arrays, so a partial file keeps every default it does not
// mention; a list (integer keys) the app sets replaces the default list whole; keys only the app has are left alone;
// and a cached configuration is not touched at all, as Laravel's own mergeConfigFrom does.

namespace Moonrise\Runtime\Tests\Feature\Config;

use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class AppConfigOverDefaultsTest extends TestCase
{
    /** @var array<string, mixed>|null The app's own config/moonrise.php for the next boot, or null for none. */
    private ?array $appConfig = null;

    private bool $configurationIsCached = false;

    /** The app's config is in place before the package's provider registers, as a real app's config/ files are. */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        if ($this->appConfig !== null) {
            $app['config']->set('moonrise', $this->appConfig);
        }

        if ($this->configurationIsCached) {
            $app->instance('config_loaded_from_cache', true);
        }
    }

    private function bootWithAppConfig(array $appConfig, bool $cached = false): void
    {
        $this->appConfig = $appConfig;
        $this->configurationIsCached = $cached;
        $this->refreshApplication();
    }

    #[Test]
    public function a_nested_key_the_app_omits_keeps_the_package_default(): void
    {
        $this->bootWithAppConfig([
            'edge' => ['secret' => 'app-secret'],
            'ecs' => ['consistency_window_seconds' => 300],
            'aws' => ['credential_source' => 'profile'],
            'assets' => ['s3_enabled' => false],
        ]);

        $this->assertSame(['up'], config('moonrise.edge.exempt'));
        $this->assertArrayHasKey('domains', config('moonrise.edge'));
        $this->assertArrayHasKey('primary_domain', config('moonrise.edge'));
        $this->assertArrayHasKey('public_url', config('moonrise.edge'));
        $this->assertArrayHasKey('agent_uri', config('moonrise.ecs'));
        $this->assertArrayHasKey('metadata_uri', config('moonrise.ecs'));
        $this->assertArrayHasKey('region', config('moonrise.aws'));
        $this->assertArrayHasKey('bucket', config('moonrise.assets'));
        $this->assertSame(15, config('moonrise.drain.tick_seconds'));
    }

    #[Test]
    public function a_nested_key_the_app_sets_wins(): void
    {
        $this->bootWithAppConfig([
            'edge' => ['secret' => 'app-secret', 'public_url' => 'https://app.example.test'],
            'drain' => ['tick_seconds' => 5],
        ]);

        $this->assertSame('app-secret', config('moonrise.edge.secret'));
        $this->assertSame('https://app.example.test', config('moonrise.edge.public_url'));
        $this->assertSame(5, config('moonrise.drain.tick_seconds'));
        $this->assertSame(1, config('moonrise.drain.want_tick_seconds'));
    }

    #[Test]
    public function a_list_the_app_sets_replaces_the_default_list_whole(): void
    {
        $this->bootWithAppConfig(['edge' => ['exempt' => ['healthz', 'ping']]]);
        $this->assertSame(['healthz', 'ping'], config('moonrise.edge.exempt'));

        // Never merged by position: a shorter list is not padded with the default's later entries.
        $this->bootWithAppConfig(['edge' => ['exempt' => []]]);
        $this->assertSame([], config('moonrise.edge.exempt'));
    }

    #[Test]
    public function keys_only_the_app_has_are_left_alone(): void
    {
        $this->bootWithAppConfig([
            'runner' => 'opentofu',
            'opentofu' => ['version' => '1.13.2', 'command' => ['tofu', '-no-color']],
            'edge' => ['sets_viewer_ip' => true],
            'aws' => ['credential_source' => 'none', 'base_profile' => 'operator'],
        ]);

        $this->assertSame('opentofu', config('moonrise.runner'));
        $this->assertSame(['version' => '1.13.2', 'command' => ['tofu', '-no-color']], config('moonrise.opentofu'));
        $this->assertTrue(config('moonrise.edge.sets_viewer_ip'));
        $this->assertSame('none', config('moonrise.aws.credential_source'));
        $this->assertSame('operator', config('moonrise.aws.base_profile'));
    }

    #[Test]
    public function an_app_without_its_own_file_gets_every_default(): void
    {
        $this->bootWithAppConfig([]);

        $this->assertSame(require __DIR__.'/../../../config/moonrise.php', config('moonrise'));
    }

    /** Lead ruling PR9: an app's explicit null wins, even over a default that reads a variable that is set. */
    #[Test]
    public function an_apps_explicit_null_wins_over_a_default_whose_variable_is_set(): void
    {
        putenv('MOONRISE_ASSETS_BUCKET=moonrise-assets-from-the-environment');

        try {
            $this->bootWithAppConfig(['assets' => ['bucket' => null]]);

            $this->assertNull(config('moonrise.assets.bucket'));
            $this->assertArrayHasKey('bucket', config('moonrise.assets'));
        } finally {
            putenv('MOONRISE_ASSETS_BUCKET');
        }
    }

    #[Test]
    public function a_cached_configuration_is_left_alone(): void
    {
        $cached = ['edge' => ['secret' => 'from-the-cache']];

        $this->bootWithAppConfig($cached, cached: true);

        $this->assertSame($cached, config('moonrise'));
    }
}
