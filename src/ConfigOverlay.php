<?php

// Lays an app's own config/moonrise.php over the package's defaults (M6.5 lane P). Laravel's mergeConfigFrom merges one
// level deep, so an app that defined moonrise.edge for its own purposes replaced the package's whole edge array and lost
// keys the runtime reads (edge.exempt, ecs.metadata_uri, assets.bucket and others). Here the app's values win at every
// level of string-keyed arrays, and a default the app does not mention stays. A list (any integer key) is a value, not a
// map: the app's list replaces the default whole and is never merged by position. An empty array is a map with no keys
// when it meets a map (it changes nothing) and an empty list when it meets a list (it empties it). An explicit null, like
// any value that is not an array, wins over the default, even one that reads a variable that is set.
//
// Two things an app could notice, compared with Laravel's merge (lead ruling PR9, both pinned by tests/Unit/ConfigOverlayTest):
// - an app's empty array laid over a map of defaults keeps the defaults; before, it emptied that section;
// - a map whose keys are numeric strings ('200' => ...) has integer keys in PHP, so it is treated as a list and the
//   app's map replaces the default whole.

declare(strict_types=1);

namespace Moonrise\Runtime;

final class ConfigOverlay
{
    /**
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $app
     * @return array<array-key, mixed>
     */
    public static function over(array $defaults, array $app): array
    {
        foreach ($app as $key => $value) {
            $default = $defaults[$key] ?? null;

            $defaults[$key] = is_array($value) && is_array($default) && self::isMap($value) && self::isMap($default)
                ? self::over($default, $value)
                : $value;
        }

        return $defaults;
    }

    /** @param array<array-key, mixed> $array */
    private static function isMap(array $array): bool
    {
        foreach (array_keys($array) as $key) {
            if (is_int($key)) {
                return false;
            }
        }

        return true;
    }
}
