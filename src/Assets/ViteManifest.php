<?php

// The files Vite's public/build/manifest.json lists (every entry's file, css and assets), checked before anything is
// published (M6-D13). Neither public nor public/build may be a symlink. Each listed path must be a plain file inside
// public/build, reached without a symlink, and neither a dotfile nor a PHP file, so a publish can only ever upload
// built, content-hashed assets. Nothing else under public/build may be a symlink, a dotfile or a PHP file either:
// listed or not, one means the build is not what Vite makes. Other files the manifest does not list (sourcemaps, the
// manifest itself, which is not content-hashed) are never published.

namespace Moonrise\Runtime\Assets;

use FilesystemIterator;
use Moonrise\Runtime\Assets\Exceptions\AssetsRefused;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final readonly class ViteManifest
{
    private const string PHP_FILE = '/\.(php\d*|phtml|phar|phps)$/i';

    /** @param list<string> $files paths relative to public/build */
    private function __construct(
        public string $sha256,
        public array $files,
    ) {}

    public static function read(string $buildDirectory): self
    {
        if (is_link($buildDirectory) || is_link(dirname($buildDirectory))) {
            throw AssetsRefused::symlinkedBuild();
        }

        $manifest = @file_get_contents($buildDirectory.'/manifest.json');

        if ($manifest === false) {
            throw AssetsRefused::noManifest();
        }

        $files = self::listedFiles(self::entries($manifest));

        foreach ($files as $file) {
            self::assertPublishable($buildDirectory, $file);
        }

        self::assertTheBuildHoldsOnlyBuildOutput($buildDirectory);

        return new self(hash('sha256', $manifest), $files);
    }

    /** @return array<array-key, mixed> */
    private static function entries(string $manifest): array
    {
        $entries = json_decode($manifest, false);

        if (! $entries instanceof \stdClass) {
            throw AssetsRefused::unreadableManifest('it is not a JSON object of entries');
        }

        return (array) $entries;
    }

    /**
     * @param  array<array-key, mixed>  $entries
     * @return list<string>
     */
    private static function listedFiles(array $entries): array
    {
        $files = [];

        foreach ($entries as $name => $entry) {
            array_push($files, ...self::filesOf((string) $name, $entry));
        }

        return array_values(array_unique($files));
    }

    /** @return list<string> */
    private static function filesOf(string $name, mixed $entry): array
    {
        if (! $entry instanceof \stdClass || ! is_string($entry->file ?? null)) {
            throw AssetsRefused::unreadableManifest("entry [{$name}] has no file");
        }

        return [$entry->file, ...self::listOf($name, 'css', $entry->css ?? []), ...self::listOf($name, 'assets', $entry->assets ?? [])];
    }

    /** @return list<string> */
    private static function listOf(string $name, string $field, mixed $files): array
    {
        if (! is_array($files) || array_filter($files, fn (mixed $file) => ! is_string($file)) !== []) {
            throw AssetsRefused::unreadableManifest("entry [{$name}]'s {$field} is not a list of files");
        }

        return array_values($files);
    }

    private static function assertPublishable(string $buildDirectory, string $file): void
    {
        $segments = explode('/', $file);

        match (true) {
            $file === '' || str_starts_with($file, '/') || str_contains($file, '\\') || str_contains($file, "\0") || in_array('..', $segments, true) || in_array('.', $segments, true) || in_array('', $segments, true) => throw AssetsRefused::path($file, 'outside public/build'),
            array_filter($segments, fn (string $segment) => str_starts_with($segment, '.')) !== [] => throw AssetsRefused::path($file, 'a dotfile'),
            preg_match(self::PHP_FILE, $file) === 1 => throw AssetsRefused::path($file, 'a PHP file'),
            self::passesThroughASymlink($buildDirectory, $segments) => throw AssetsRefused::path($file, 'a symlink, or inside one'),
            ! is_file($buildDirectory.'/'.$file) => throw AssetsRefused::path($file, 'missing from public/build'),
            default => null,
        };
    }

    /**
     * Every entry under public/build, listed or not: a symlink, a dotfile (or dot-directory) or a PHP file means the
     * build output is not what Vite makes, so the run stops. Symlinked directories are reported, never entered.
     */
    private static function assertTheBuildHoldsOnlyBuildOutput(string $buildDirectory): void
    {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($buildDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        foreach ($entries as $entry) {
            $path = substr($entry->getPathname(), strlen($buildDirectory) + 1);

            match (true) {
                $entry->isLink() => throw AssetsRefused::inBuild($path, 'a symlink'),
                str_starts_with($entry->getFilename(), '.') => throw AssetsRefused::inBuild($path, 'a dotfile'),
                $entry->isFile() && preg_match(self::PHP_FILE, $entry->getFilename()) === 1 => throw AssetsRefused::inBuild($path, 'a PHP file'),
                default => null,
            };
        }
    }

    /** @param list<string> $segments */
    private static function passesThroughASymlink(string $buildDirectory, array $segments): bool
    {
        $path = $buildDirectory;

        foreach ($segments as $segment) {
            $path .= '/'.$segment;

            if (is_link($path)) {
                return true;
            }
        }

        return false;
    }
}
