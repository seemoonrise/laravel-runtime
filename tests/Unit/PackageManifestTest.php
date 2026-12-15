<?php

// Unit tests for what the package ships to apps: the launchers Composer links into vendor/bin, and the shared
// variable list beside the code that reads it.

namespace Moonrise\Runtime\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PackageManifestTest extends TestCase
{
    #[Test]
    #[TestWith(['bin/moonrise-env'])]
    #[TestWith(['bin/moonrise-worker'])]
    public function composer_links_each_launcher_into_vendor_bin(string $binary): void
    {
        $this->assertContains($binary, $this->manifest()['bin'] ?? []);
    }

    #[Test]
    public function the_package_is_named_for_the_runtime_and_replaces_its_earlier_name(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('moonrise/laravel-runtime', $manifest['name']);
        $this->assertSame(['moonrise/laravel' => 'self.version'], $manifest['replace'] ?? null);
    }

    #[Test]
    public function the_homepage_and_support_links_point_at_the_repository(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('https://github.com/seemoonrise/laravel-runtime', $manifest['homepage'] ?? null);
        $this->assertSame('https://github.com/seemoonrise/laravel-runtime/issues', $manifest['support']['issues'] ?? null);
        $this->assertSame('https://github.com/seemoonrise/laravel-runtime', $manifest['support']['source'] ?? null);
    }

    #[Test]
    public function the_readme_installs_the_new_name_and_points_apps_on_the_earlier_one_at_it(): void
    {
        $readme = (string) file_get_contents($this->packagePath('README.md'));

        $this->assertStringStartsWith('# moonrise/laravel-runtime', $readme);
        $this->assertStringContainsString('composer require moonrise/laravel-runtime', $readme);
        $this->assertDoesNotMatchRegularExpression('/composer require moonrise\/laravel(?!-runtime)/', $readme);
        $this->assertStringContainsString('moonrise/laravel`', $readme, 'the README has one line for apps still on the earlier name');
    }

    #[Test]
    public function every_listed_launcher_exists_and_is_executable(): void
    {
        foreach ($this->manifest()['bin'] ?? [] as $binary) {
            $path = $this->packagePath($binary);

            $this->assertFileExists($path);
            $this->assertTrue(is_executable($path), "{$binary} is not executable.");
            $this->assertStringStartsWith('#!/usr/bin/env ', (string) file_get_contents($path));
        }
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->packagePath('composer.json')), true);
    }

    private function packagePath(string $relative): string
    {
        return dirname(__DIR__, 2).'/'.$relative;
    }
}
