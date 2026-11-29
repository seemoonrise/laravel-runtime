<?php

// Unit test pinning the Flysystem internal that AclFreeDisks writes for a disk built before Moonrise registered: the
// private Config property of League\Flysystem\Filesystem and its extend(). It runs on every matrix leg, so a
// Flysystem upgrade that moves them fails here, loudly, while the runtime itself falls back to rebuilding the disk.

namespace Moonrise\Runtime\Tests\Unit\Resources;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Moonrise\Runtime\Resources\AclFreeDisks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionNamedType;
use ReflectionProperty;

final class FlysystemInternalsTest extends TestCase
{
    #[Test]
    public function the_installed_flysystem_keeps_its_settings_where_moonrise_writes_them(): void
    {
        $property = new ReflectionProperty(Filesystem::class, AclFreeDisks::$flysystemConfigProperty);
        $type = $property->getType();

        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame(Config::class, $type->getName());
        $this->assertFalse($property->isReadOnly());
    }

    #[Test]
    public function extending_those_settings_turns_off_retained_visibility(): void
    {
        $filesystem = new Filesystem(class_exists(InMemoryFilesystemAdapter::class) ? new InMemoryFilesystemAdapter : new LocalFilesystemAdapter(sys_get_temp_dir()), ['visibility' => 'private']);
        $property = new ReflectionProperty(Filesystem::class, AclFreeDisks::$flysystemConfigProperty);

        $property->setValue($filesystem, $property->getValue($filesystem)->extend(['retain_visibility' => false]));

        $this->assertFalse($property->getValue($filesystem)->get(Config::OPTION_RETAIN_VISIBILITY));
        $this->assertSame('private', $property->getValue($filesystem)->get(Config::OPTION_VISIBILITY));
    }
}
