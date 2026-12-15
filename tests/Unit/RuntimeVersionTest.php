<?php

// Unit tests for which installed Composer package says what version of the runtime an image carries: moonrise/laravel-runtime,
// or moonrise/laravel for an app that still requires the package under its earlier name. The new name wins when Composer
// knows both (the new package replaces the old name, whose entry then holds no version of its own).

namespace Moonrise\Runtime\Tests\Unit;

use Composer\InstalledVersions;
use Moonrise\Runtime\RuntimeVersion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RuntimeVersionTest extends TestCase
{
    #[Test]
    public function the_new_package_name_is_read(): void
    {
        $this->assertSame('1.5.0', RuntimeVersion::installed(fn (string $name): ?string => $name === 'moonrise/laravel-runtime' ? '1.5.0' : null));
    }

    #[Test]
    public function an_app_still_on_the_earlier_name_is_read_from_that_name(): void
    {
        $this->assertSame('1.4.0', RuntimeVersion::installed(fn (string $name): ?string => $name === 'moonrise/laravel' ? '1.4.0' : null));
    }

    #[Test]
    public function the_new_name_wins_when_both_answer(): void
    {
        $this->assertSame('1.5.0', RuntimeVersion::installed(fn (string $name): ?string => ['moonrise/laravel-runtime' => '1.5.0', 'moonrise/laravel' => '1.4.0'][$name] ?? null));
    }

    #[Test]
    public function neither_name_installed_is_no_version(): void
    {
        $this->assertNull(RuntimeVersion::installed(fn (string $name): ?string => null));
    }

    #[Test]
    public function the_default_lookup_reads_this_installation_under_either_name(): void
    {
        $root = InstalledVersions::getRootPackage()['pretty_version'];

        $this->assertSame($root, RuntimeVersion::installed());
    }
}
