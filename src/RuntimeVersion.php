<?php

// Which version of this package an image carries, read from Composer's own record of what is installed. The package is
// moonrise/laravel-runtime and replaces its earlier name, moonrise/laravel: an app on either name has this code, so
// both are read, the new one first (a replaced name has an entry of its own but no version, so the new name always
// answers when it is installed).

namespace Moonrise\Runtime;

use Composer\InstalledVersions;

final class RuntimeVersion
{
    public const string NAME = 'moonrise/laravel-runtime';

    public const string EARLIER_NAME = 'moonrise/laravel';

    /**
     * @param  (callable(string): ?string)|null  $versionOf  the pretty version of an installed package, or null when it is not
     *                                                       (Composer's record unless a test gives its own)
     */
    public static function installed(?callable $versionOf = null): ?string
    {
        $versionOf ??= static fn (string $name): ?string => InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;

        foreach ([self::NAME, self::EARLIER_NAME] as $name) {
            $version = $versionOf($name);

            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }
}
