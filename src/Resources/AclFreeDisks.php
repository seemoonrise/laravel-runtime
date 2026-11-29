<?php

// Builds every "s3" disk (M6-D1): one on a Moonrise or attached bucket (a bucket MOONRISE_BUCKET_* names, on AWS
// itself, so the default s3 disk counts) sends no ACL and copies without reading the source's ACL first, since a
// bucket-owner-enforced bucket has none worth keeping and the workload role may not read it. Laravel does the same
// for R2. Every other disk is built exactly as before. An s3 builder the app or a package registers (before Moonrise,
// or while providers boot) still builds every disk, and Moonrise only removes the ACL from the clients it returns;
// one registered after the app has booted replaces this one.

namespace Moonrise\Runtime\Resources;

use Aws\S3\S3ClientInterface;
use Error;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use League\Flysystem\Filesystem as Flysystem;
use Moonrise\Runtime\Logging\LogLine;
use ReflectionException;
use ReflectionFunction;
use ReflectionProperty;

final class AclFreeDisks
{
    /**
     * The private property of League\Flysystem\Filesystem that holds its settings, written for a disk built before
     * Moonrise registered. FlysystemInternalsTest pins it on every matrix leg; a test also names a missing one to
     * prove the fallback.
     */
    public static string $flysystemConfigProperty = 'config';

    /**
     * @param  list<string>  $buckets
     * @param  \Closure(): LogLine  $log
     * @param  (\Closure(mixed, array<string, mixed>): mixed)|null  $earlier  an s3 builder registered before this one
     */
    public function __construct(
        private readonly FilesystemManager $manager,
        private readonly array $buckets,
        private readonly \Closure $log,
        private readonly ?\Closure $earlier = null,
    ) {}

    /**
     * Registers the builder (around any s3 builder already registered, so that one still builds) unless it is
     * already in place, and fixes every disk Laravel already built on one of these buckets.
     *
     * @param  list<string>  $buckets
     * @param  \Closure(): LogLine  $log  only asked for when a disk has to be rebuilt
     */
    public static function registerOn(FilesystemManager $manager, array $buckets, \Closure $log): void
    {
        $current = (fn (): ?\Closure => $this->customCreators['s3'] ?? null)->call($manager);

        if ($current !== null && (new ReflectionFunction($current))->getClosureThis() instanceof self) {
            return;
        }

        $builder = new self($manager, $buckets, $log, $current);
        $manager->extend('s3', $builder(...));
        $builder->fixDisksAlreadyBuilt();
    }

    /**
     * A disk Laravel already built may be held elsewhere too (filesystem.disk, a service's own reference), so it is
     * fixed in place: its client loses the ACL, and its Flysystem copies stop reading the source's ACL.
     */
    private function fixDisksAlreadyBuilt(): void
    {
        $built = (fn (): array => $this->disks)->call($this->manager);

        foreach ($built as $name => $disk) {
            $config = (fn (): array => (array) $this->getConfig((string) $name))->call($this->manager);

            if ($this->isMoonriseBucket($config)) {
                $this->dropAclsFrom($disk);
                $this->copyWithoutReadingAcls((string) $name, $disk, $config);
            }
        }
    }

    /**
     * Writes Flysystem's private settings, so it fails safe: should a Flysystem upgrade move them, the app still
     * boots, the manager forgets the disk (the next Storage::disk() builds it through this builder) and one line names
     * it. A reference held from before keeps sending no ACL, but its copies read the source's ACL first.
     *
     * @param  array<string, mixed>  $config
     */
    private function copyWithoutReadingAcls(string $name, mixed $disk, array $config): void
    {
        $flysystem = $disk instanceof FilesystemAdapter ? $disk->getDriver() : null;

        if (! $flysystem instanceof Flysystem || array_key_exists('retain_visibility', $config)) {
            return;
        }

        try {
            $settings = new ReflectionProperty(Flysystem::class, self::$flysystemConfigProperty);
            $settings->setValue($flysystem, $settings->getValue($flysystem)->extend(['retain_visibility' => false]));
        } catch (ReflectionException|Error) {
            $this->manager->forgetDisk($name);
            ($this->log)()->write('disk-rebuilt', ['disk' => $name, 'reason' => 'flysystem-settings-unreachable']);
        }
    }

    /** @param array<string, mixed> $config */
    public function __invoke(mixed $app, array $config): mixed
    {
        if (! $this->isMoonriseBucket($config)) {
            return $this->build($app, $config);
        }

        $disk = $this->build($app, $config + ['retain_visibility' => false]);
        $this->dropAclsFrom($disk);

        return $disk;
    }

    private function dropAclsFrom(mixed $disk): void
    {
        $client = self::clientOf($disk);

        if ($client !== null) {
            DropAclMiddleware::addTo($client, $this->buckets);
        }
    }

    /** Laravel's own S3 disk, or a plain FilesystemAdapter an app builds around Flysystem's S3 adapter. */
    private static function clientOf(mixed $disk): ?S3ClientInterface
    {
        if ($disk instanceof AwsS3V3Adapter) {
            return $disk->getClient();
        }

        $adapter = $disk instanceof FilesystemAdapter ? $disk->getAdapter() : null;

        return $adapter instanceof FlysystemS3Adapter ? (new ReflectionProperty(FlysystemS3Adapter::class, 'client'))->getValue($adapter) : null;
    }

    /** @param array<string, mixed> $config */
    private function build(mixed $app, array $config): mixed
    {
        return $this->earlier === null ? $this->manager->createS3Driver($config) : ($this->earlier)($app, $config);
    }

    /** @param array<string, mixed> $config */
    private function isMoonriseBucket(array $config): bool
    {
        return in_array($config['bucket'] ?? null, $this->buckets, true) && empty($config['endpoint']);
    }
}
