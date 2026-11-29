<?php

// M6-D1 option (b): the compiler writes a pointer for the default database and cache instead of their full named
// bindings, to keep within Lambda's environment budget:
//   MOONRISE_DATABASE_DEFAULT={key}   database.connections.{key} from DB_CONNECTION, DB_HOST, DB_PORT, DB_DATABASE,
//                                     DB_USERNAME and DB_PASSWORD
//   MOONRISE_CACHE_DEFAULT={key}      database.redis.{key} from REDIS_URL (and REDIS_PASSWORD when set)
// Each pointer becomes the binding a full MOONRISE_* binding with the same values would be, so RegisterBindings builds
// both alike. A full binding for the same key wins; a pointer with missing values, or naming no key or an engine
// Moonrise does not run, or a cache's Laravel structural key (client, options, clusters), adds nothing. Each of those is a note to log, never a stop at boot, and never a value.

namespace Moonrise\Runtime\Resources;

final class DefaultStorePointers
{
    private const string DATABASE = 'MOONRISE_DATABASE_DEFAULT';

    private const string CACHE = 'MOONRISE_CACHE_DEFAULT';

    /** A spec key, as the compiler writes it (the spec's SpecValue::SLUG_PATTERN). */
    private const string KEY = '/^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){0,39}$/D';

    /** DB_* variable => the binding's field. */
    private const array DATABASE_VALUES = [
        'DB_CONNECTION' => 'driver',
        'DB_HOST' => 'host',
        'DB_PORT' => 'port',
        'DB_DATABASE' => 'database',
        'DB_USERNAME' => 'username',
        'DB_PASSWORD' => 'password',
    ];

    private const array DRIVERS = ['mysql', 'pgsql'];

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, array{driver: string, host: string, port: string, database: string, username: string, password: string}>  $databases  the full bindings read
     * @param  list<array{kind: string, key: ?string, outcome: string, missing: ?string}>  $notes  appended to
     * @return array<string, array{driver: string, host: string, port: string, database: string, username: string, password: string}>
     */
    public static function databases(array $environment, array $databases, array &$notes): array
    {
        $key = self::pointedKey($environment, self::DATABASE, 'database', $databases, $notes);

        if ($key === null) {
            return $databases;
        }

        $missing = self::missing($environment, array_keys(self::DATABASE_VALUES));

        if ($missing !== []) {
            $notes[] = self::note('database', $key, 'values missing', $missing);

            return $databases;
        }

        if (! in_array($environment['DB_CONNECTION'], self::DRIVERS, true)) {
            $notes[] = self::note('database', $key, 'unknown driver');

            return $databases;
        }

        $databases[$key] = [];

        foreach (self::DATABASE_VALUES as $variable => $field) {
            $databases[$key][$field] = $environment[$variable];
        }

        return $databases;
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, array{url: string, password: ?string}>  $caches  the full bindings read
     * @param  list<array{kind: string, key: ?string, outcome: string, missing: ?string}>  $notes  appended to
     * @return array<string, array{url: string, password: ?string}>
     */
    public static function caches(array $environment, array $caches, array &$notes): array
    {
        $key = self::pointedKey($environment, self::CACHE, 'cache', $caches, $notes);

        if ($key === null) {
            return $caches;
        }

        if (in_array($key, RegisterBindings::REDIS_KEYS, true)) {
            $notes[] = self::note('cache', $key, 'reserved key');

            return $caches;
        }

        $missing = self::missing($environment, ['REDIS_URL']);

        if ($missing !== []) {
            $notes[] = self::note('cache', $key, 'values missing', $missing);

            return $caches;
        }

        $caches[$key] = ['url' => $environment['REDIS_URL'], 'password' => ($environment['REDIS_PASSWORD'] ?? '') ?: null];

        return $caches;
    }

    /**
     * The key a pointer names, when it is one and no full binding already has it.
     *
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>  $bound
     * @param  list<array{kind: string, key: ?string, outcome: string, missing: ?string}>  $notes
     */
    private static function pointedKey(array $environment, string $variable, string $kind, array $bound, array &$notes): ?string
    {
        if (! isset($environment[$variable])) {
            return null;
        }

        $key = $environment[$variable];

        if (preg_match(self::KEY, $key) !== 1) {
            $notes[] = self::note($kind, null, 'not a key');

            return null;
        }

        if (isset($bound[$key])) {
            $notes[] = self::note($kind, $key, 'full binding wins');

            return null;
        }

        return $key;
    }

    /**
     * @param  array<string, string>  $environment
     * @param  list<string>  $variables
     * @return list<string>
     */
    private static function missing(array $environment, array $variables): array
    {
        return array_values(array_filter($variables, fn (string $variable): bool => ($environment[$variable] ?? '') === ''));
    }

    /**
     * @param  list<string>  $missing
     * @return array{kind: string, key: ?string, outcome: string, missing: ?string}
     */
    private static function note(string $kind, ?string $key, string $outcome, array $missing = []): array
    {
        return ['kind' => $kind, 'key' => $key, 'outcome' => $outcome, 'missing' => $missing === [] ? null : implode(',', $missing)];
    }
}
