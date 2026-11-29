<?php

// The named bindings M6-D1 writes for every resource a workload uses, read from the process environment:
//   MOONRISE_DATABASE_{KEY}_{DRIVER,HOST,PORT,DATABASE,USERNAME,PASSWORD}   a database connection (mysql or pgsql)
//   MOONRISE_CACHE_{KEY}_URL, MOONRISE_CACHE_{KEY}_PASSWORD                  a Redis connection (no password before tokens)
//   MOONRISE_BUCKET_{KEY}                                                     an S3 disk on that bucket
// and the default database's and cache's pointers (DefaultStorePointers), read as the bindings they stand for.
// {KEY} is the resource's key upper-cased with "-" as "_". Keys hold no "_", so the name comes back exactly, and a
// field is always the last segment, so a key that ends like a field still reads correctly.

namespace Moonrise\Runtime\Resources;

use Moonrise\Runtime\Resources\Exceptions\UnusableResourceBinding;

final readonly class ResourceBindings
{
    private const string DATABASE = '/^MOONRISE_DATABASE_([A-Z0-9_]+)_(DRIVER|HOST|PORT|DATABASE|USERNAME|PASSWORD)$/';

    private const string CACHE = '/^MOONRISE_CACHE_([A-Z0-9_]+)_(URL|PASSWORD)$/';

    private const string BUCKET = '/^MOONRISE_BUCKET_([A-Z0-9_]+)$/';

    private const array DATABASE_FIELDS = ['DRIVER', 'HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'];

    private const array DRIVERS = ['mysql', 'pgsql'];

    /**
     * @param  array<string, array{driver: string, host: string, port: string, database: string, username: string, password: string}>  $databases
     * @param  array<string, array{url: string, password: ?string}>  $caches
     * @param  array<string, string>  $buckets  name => bucket
     * @param  list<array{kind: string, key: ?string, outcome: string, missing: ?string}>  $notes  what the default store's pointers could not bind, to log
     */
    private function __construct(
        public array $databases,
        public array $caches,
        public array $buckets,
        public array $notes = [],
    ) {}

    /** @param array<string, string> $environment as getenv() returns it */
    public static function fromEnvironment(array $environment): self
    {
        $notes = [];
        $databases = DefaultStorePointers::databases($environment, self::databases(self::grouped($environment, self::DATABASE)), $notes);
        $caches = DefaultStorePointers::caches($environment, self::caches(self::grouped($environment, self::CACHE)), $notes);

        return new self($databases, $caches, self::buckets($environment), $notes);
    }

    public function isEmpty(): bool
    {
        return $this->databases === [] && $this->caches === [] && $this->buckets === [];
    }

    /** @return list<string> every bucket this workload is bound to */
    public function bucketNames(): array
    {
        return array_values($this->buckets);
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, array<string, string>> KEY => FIELD => value
     */
    private static function grouped(array $environment, string $pattern): array
    {
        $groups = [];

        foreach ($environment as $name => $value) {
            if (preg_match($pattern, (string) $name, $matches) === 1) {
                $groups[$matches[1]][$matches[2]] = (string) $value;
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, array<string, string>>  $groups
     * @return array<string, array{driver: string, host: string, port: string, database: string, username: string, password: string}>
     */
    private static function databases(array $groups): array
    {
        $databases = [];

        foreach ($groups as $key => $fields) {
            self::requireFields("MOONRISE_DATABASE_{$key}", $fields, self::DATABASE_FIELDS);
            self::requireKnownDriver("MOONRISE_DATABASE_{$key}_DRIVER", $fields['DRIVER']);

            $databases[self::name($key)] = [
                'driver' => $fields['DRIVER'],
                'host' => $fields['HOST'],
                'port' => $fields['PORT'],
                'database' => $fields['DATABASE'],
                'username' => $fields['USERNAME'],
                'password' => $fields['PASSWORD'],
            ];
        }

        return $databases;
    }

    /**
     * @param  array<string, array<string, string>>  $groups
     * @return array<string, array{url: string, password: ?string}>
     */
    private static function caches(array $groups): array
    {
        $caches = [];

        foreach ($groups as $key => $fields) {
            self::requireFields("MOONRISE_CACHE_{$key}", $fields, ['URL']);

            $caches[self::name($key)] = ['url' => $fields['URL'], 'password' => ($fields['PASSWORD'] ?? '') ?: null];
        }

        return $caches;
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    private static function buckets(array $environment): array
    {
        $buckets = [];

        foreach ($environment as $name => $bucket) {
            if (preg_match(self::BUCKET, (string) $name, $matches) !== 1) {
                continue;
            }

            self::requireFields('MOONRISE_BUCKET', [$matches[1] => (string) $bucket], [$matches[1]]);
            $buckets[self::name($matches[1])] = (string) $bucket;
        }

        return $buckets;
    }

    /**
     * @param  array<string, string>  $fields
     * @param  list<string>  $required
     */
    private static function requireFields(string $prefix, array $fields, array $required): void
    {
        $missing = array_values(array_filter($required, fn (string $field) => ($fields[$field] ?? '') === ''));

        if ($missing !== []) {
            throw UnusableResourceBinding::missing(array_map(fn (string $field) => "{$prefix}_{$field}", $missing));
        }
    }

    private static function requireKnownDriver(string $variable, string $driver): void
    {
        if (! in_array($driver, self::DRIVERS, true)) {
            throw UnusableResourceBinding::unknownDriver($variable, $driver);
        }
    }

    private static function name(string $key): string
    {
        return str_replace('_', '-', strtolower($key));
    }
}
