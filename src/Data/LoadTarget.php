<?php

// The database moonrise:data:load replaces (R90, R91), found and proved before it connects: the connection it will use
// and the values the environment says that connection must reach. Three shapes, as the compiler (AppEnvironment) writes them:
//   a named binding (MOONRISE_DATABASE_{KEY}_*), a database that is not its environment's default: the connection
//     RegisterBindings made for {resource} from it;
//   with --default and the default pointer (MOONRISE_DATABASE_DEFAULT={resource}, two or more databases): the
//     connection RegisterBindings made for {resource} from DB_* (the pointer read as DefaultStorePointers reads it);
//   with --default and no pointer (one database): DB_* read as DefaultStorePointers would read a pointer to {resource},
//     through the app's default connection (config('database.default')), the one the app itself uses for them.
// Every shape then proves the connection is one plain MySQL connection (no read or write split, no socket) whose
// effective host, port, database and username are exactly the environment's, and refuses otherwise, naming variables
// and connections, never a value. Without --default the default database's DB_* alone are never a target.

namespace Moonrise\Runtime\Data;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use Moonrise\Runtime\Resources\DefaultStorePointers;
use Moonrise\Runtime\Resources\ResourceBindings;
use Throwable;

final readonly class LoadTarget
{
    public const string POINTER = 'MOONRISE_DATABASE_DEFAULT';

    /** What the default database's values must reach, in the words a refusal uses. */
    private const string DEFAULT_VALUES = 'DB_HOST, DB_PORT, DB_DATABASE and DB_USERNAME';

    /**
     * @param  string  $connectionName  the database.connections entry it uses
     * @param  string  $database  the schema the connection must be in (SELECT DATABASE())
     * @param  list<string>  $secrets  never printed: the password the environment and the connection hold
     */
    private function __construct(
        public Connection $connection,
        public string $connectionName,
        public string $database,
        public array $secrets,
    ) {}

    /**
     * @param  array<string, string>  $environment  as getenv() returns it
     *
     * @throws DataLoadRefused
     */
    public static function resolve(string $resource, bool $default, array $environment, Config $config, ConnectionResolverInterface $databases): self
    {
        try {
            $bindings = ResourceBindings::fromEnvironment($environment);
        } catch (Throwable) {
            throw new DataLoadRefused('this workload\'s database bindings cannot be read');
        }

        if (! $default) {
            return self::named($resource, $bindings->databases[$resource] ?? null, $config, $databases);
        }

        if (isset($environment[self::POINTER])) {
            return self::pointed($resource, $environment, $bindings, $config, $databases);
        }

        return self::conventional($resource, $environment, $bindings, $config, $databases);
    }

    /**
     * Today's path (R90): the named binding (or the pointer, which ResourceBindings reads as one) for {resource}.
     *
     * @param  array{driver: string, host: string, port: string, database: string, username: string, password: string}|null  $binding
     *
     * @throws DataLoadRefused
     */
    private static function named(string $resource, ?array $binding, Config $config, ConnectionResolverInterface $databases): self
    {
        if ($binding === null) {
            throw new DataLoadRefused("this workload has no binding for {$resource}");
        }

        self::requireMysql($resource, $binding['driver']);

        return self::proved($resource, $binding, $config, $databases, "database.connections.{$resource} is the app's own entry, not Moonrise's binding for {$resource}");
    }

    /**
     * --default with the pointer: it must name {resource}, and its values (DB_*) must be what ResourceBindings read
     * for it, never a full binding of the same key (the compiler never writes both).
     *
     * @param  array<string, string>  $environment
     *
     * @throws DataLoadRefused
     */
    private static function pointed(string $resource, array $environment, ResourceBindings $bindings, Config $config, ConnectionResolverInterface $databases): self
    {
        if ($environment[self::POINTER] !== $resource) {
            throw new DataLoadRefused("{$resource} is not this workload's default database: ".self::POINTER.' names another');
        }

        foreach ($bindings->notes as $note) {
            if ($note['kind'] === 'database') {
                throw new DataLoadRefused(self::unbound($resource, $note, $environment));
            }
        }

        return self::named($resource, $bindings->databases[$resource] ?? null, $config, $databases);
    }

    /**
     * --default without the pointer (one database): DB_* as the pointer would read them, through the app's default
     * connection. A full binding for {resource} means it is not the default.
     *
     * @param  array<string, string>  $environment
     *
     * @throws DataLoadRefused
     */
    private static function conventional(string $resource, array $environment, ResourceBindings $bindings, Config $config, ConnectionResolverInterface $databases): self
    {
        if (isset($bindings->databases[$resource])) {
            throw new DataLoadRefused("{$resource} has its own binding, so it is not this workload's default database");
        }

        $notes = [];
        $binding = DefaultStorePointers::databases([...$environment, self::POINTER => $resource], [], $notes)[$resource] ?? null;

        if ($binding === null) {
            throw new DataLoadRefused(self::unbound($resource, $notes[0] ?? ['kind' => 'database', 'key' => $resource, 'outcome' => 'values missing', 'missing' => null], $environment));
        }

        self::requireMysql($resource, $binding['driver']);

        $name = $config->get('database.default');

        if (! is_string($name) || $name === '') {
            throw new DataLoadRefused('the app has no default connection (database.default) for '.self::DEFAULT_VALUES.' to reach');
        }

        return self::proved($resource, $binding, $config, $databases, "database.connections.{$name}, the app's default connection, is not one MySQL connection to ".self::DEFAULT_VALUES, $name);
    }

    /**
     * The connection, made but not connected, reaching exactly the binding's values.
     *
     * @param  array{driver: string, host: string, port: string, database: string, username: string, password: string}  $binding
     *
     * @throws DataLoadRefused
     */
    private static function proved(string $resource, array $binding, Config $config, ConnectionResolverInterface $databases, string $refusal, ?string $name = null): self
    {
        $name ??= $resource;
        $entry = $config->get("database.connections.{$name}");

        if (! is_array($entry) || ! self::plainMysql($entry)) {
            throw new DataLoadRefused($refusal);
        }

        try {
            $connection = $databases->connection($name);
        } catch (Throwable) {
            throw new DataLoadRefused($refusal);
        }

        if (! $connection instanceof Connection || ! self::plainMysql((array) $connection->getConfig())) {
            throw new DataLoadRefused($refusal);
        }

        $reaches = array_map(fn (string $option): string => self::text($connection->getConfig($option)), ['host', 'port', 'database', 'username']);

        if ($reaches !== [$binding['host'], $binding['port'], $binding['database'], $binding['username']]) {
            throw new DataLoadRefused($refusal);
        }

        $password = $connection->getConfig('password');

        return new self($connection, $name, $binding['database'], array_values(array_filter([$binding['password'], is_string($password) ? $password : ''], fn (string $secret): bool => $secret !== '')));
    }

    /**
     * MySQL, one host (no read or write split), and no socket, which PDO would use instead of the host.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function plainMysql(array $config): bool
    {
        return ($config['driver'] ?? null) === 'mysql' && ! isset($config['read']) && ! isset($config['write']) && in_array($config['unix_socket'] ?? null, [null, ''], true);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : "\0not a single value";
    }

    /**
     * @throws DataLoadRefused
     */
    private static function requireMysql(string $resource, string $driver): void
    {
        if ($driver !== 'mysql') {
            throw new DataLoadRefused("{$resource} is a {$driver} database: Moonrise loads into MySQL only");
        }
    }

    /**
     * Why the default database's values bind nothing, in names only.
     *
     * @param  array{kind: string, key: ?string, outcome: string, missing: ?string}  $note
     * @param  array<string, string>  $environment
     */
    private static function unbound(string $resource, array $note, array $environment): string
    {
        return match ($note['outcome']) {
            'values missing' => "this workload has no binding for {$resource}: ".($note['missing'] === null ? 'its default database\'s variables are' : str_replace(',', ', ', $note['missing']).(str_contains($note['missing'], ',') ? ' are' : ' is')).' not set',
            'unknown driver' => "{$resource} is a ".(preg_match('/^[a-z0-9_]{1,20}$/D', $environment['DB_CONNECTION'] ?? '') === 1 ? $environment['DB_CONNECTION'] : 'non-MySQL').' database: Moonrise loads into MySQL only',
            'not a key' => "{$resource} is not a database key",
            default => "{$resource} has its own binding as well as ".self::POINTER.', so Moonrise cannot tell which it is',
        };
    }
}
