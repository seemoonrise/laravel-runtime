<?php

// `php artisan moonrise:data:load {resource} --check` or
// `php artisan moonrise:data:load {resource} --bucket=B --key=data-moves/... [--bytes=N --sha256=HEX] [--replace]` (R90):
// a Moonrise one-off task runs it on the app image to load a copy of the Laravel Cloud database (the dump the control
// plane's generated script made, DumpTrailer's format) into this environment's own database, which {resource} names by
// its key. The target is that key's named binding only (MOONRISE_DATABASE_{KEY}_* or the default pointer): it refuses
// when the workload has no binding of that name, when it is not MySQL, or when database.connections.{resource} is the
// app's own entry reaching anywhere else, so it can never load into a database the app's DB_* happen to point at.
//   --check   connects, and reports the server's version, every table with whether it holds a row (SELECT 1 LIMIT 1),
//             whether the database counts as empty (no row outside migrations and the skipped tables below), its
//             views, the runtime's version and the free space for the download. Changes nothing, downloads nothing.
//   load      (1) refuses a database that holds data unless --replace (deleting nothing); (2) downloads the copy from
//             the transfer bucket with the task's own role (R11: GetObject on data-moves/* only, so the arguments are
//             names, never a secret), resuming with Range (ObjectDownload); (3) checks --bytes and --sha256 when the
//             dump reported them (route A; optional, R15), then reads the whole copy once without running anything:
//             gzip intact, every statement ended, mysqldump's last line and the trailer present, the bytes before the
//             trailer matching its contentBytes and contentSha256 (always: on route B this is the integrity check),
//             and (R13) no trigger or routine when the server's binary logging would refuse
//             them from this user (log_bin on, log_bin_trust_function_creators off; --check reports it as
//             storedProgramsAllowed); (4) only then drops every table
//             and view (with --replace, or when the database holds no data) and runs the dump's statements one by one
//             (StatementReader: DELIMITER blocks, DEFINER stripped), skipping the rows (never the CREATE) of every
//             database queue connection's table and of the database cache store's lock table (cache_locks), so
//             production's queued jobs and held locks never exist here, even for a moment; (5) counts every table.
// Machine-readable lines go through LogLine (stderr), names, sizes and counts only, never a value or the password: a
// progress line at most every moonrise.data.progress_seconds while it downloads, verifies and loads
//   {"moonrise":"data-load","phase":"loading","resource":"database","read":1048576,"of":6198372,"table":"users","statements":120,"of_statements":4210}
// and one final result line:
//   {"moonrise":"data-load","phase":"result","resource":"database","outcome":"loaded","targetChanged":true,
//    "bytes":6198372,"sha256":"...","statements":4210,"seconds":212,"mode":"rehearsal","sourceVersion":"8.0.36",
//    "matches":true,"tables":{"users":{"inserted":1204,"count":1204,"source":1204}},"skippedInserts":{"jobs":3}}
//   {"moonrise":"data-load","phase":"result","resource":"database","outcome":"checked","database":"app",...}
//   {"moonrise":"data-load","phase":"result","resource":"database","outcome":"refused","targetChanged":false,"reason":"..."}
//   {"moonrise":"data-load","phase":"result","resource":"database","outcome":"failed","targetChanged":true,"reason":"...","tablesLoaded":84,"tablesInDump":212}
// exiting 0 (loaded or checked), EXIT_REFUSED (refused: nothing in the database changed) or 1 (failed: targetChanged
// says whether the database is now partly copied).

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionResolverInterface;
use Moonrise\Runtime\Data\DumpTrailer;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use Moonrise\Runtime\Data\FingerprintedLines;
use Moonrise\Runtime\Data\GzipLines;
use Moonrise\Runtime\Data\ObjectDownload;
use Moonrise\Runtime\Data\StatementReader;
use Moonrise\Runtime\Data\TargetSchema;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Resources\ResourceBindings;
use Moonrise\Runtime\RuntimeVersion;
use PDOException;
use ReflectionClass;
use Throwable;

final class DataLoadCommand extends Command
{
    /** EX_CONFIG: nothing in the database changed. */
    public const int EXIT_REFUSED = 78;

    /** The only prefix the task role may read in the transfer bucket. */
    public const string KEY_PREFIX = 'data-moves/';

    /** Never copied beside each database queue connection's table: a copied lock makes Moonrise skip work until it expires. */
    public const array ALWAYS_SKIPPED = ['cache_locks'];

    /** What a server with binary logging refuses from a user without SUPER while log_bin_trust_function_creators is 0. */
    private const array NEEDS_TRUSTED_CREATORS = ['trigger', 'function', 'procedure'];

    public const string STORED_PROGRAMS_REFUSED = 'This copy has triggers, functions or procedures, and Moonrise\'s database does not let the app\'s user create them yet. Copy an app without them, or ask Moonrise to support them.';

    /** Rows here do not make a database "hold data": a fresh environment's deploy has already run its migrations. */
    private const array EMPTY_ANYWAY = ['migrations'];

    protected $signature = 'moonrise:data:load
                            {resource : The managed database\'s key, as its binding names it}
                            {--check : Report whether the database holds data, and its tables, changing nothing}
                            {--bucket= : The environment\'s transfer bucket, which holds the copy}
                            {--key= : The copy\'s key in it, under data-moves/}
                            {--bytes= : The copy\'s size in bytes, when the dump reported it (otherwise S3\'s)}
                            {--sha256= : The copy\'s SHA-256 (hex), when the dump reported it}
                            {--replace : Replace every table even when the database already holds data}';

    protected $description = 'Load a copy of another MySQL database into this environment\'s database, replacing every table';

    private LogLine $log;

    private string $resource = '';

    /** @var list<string> values never printed: the database password */
    private array $secrets = [];

    private float $lastProgress = 0.0;

    /** @var list<string> the tables holding rows that made it refuse, for the panel to list */
    private array $refusedFor = [];

    public function handle(Config $config, ConnectionResolverInterface $databases, LogLine $log): int
    {
        $this->log = $log;
        $this->resource = (string) $this->argument('resource');
        $started = microtime(true);
        $skipped = self::skippedTables($config);

        try {
            [$schema, $database] = $this->target($config, $databases);

            if ($this->option('check')) {
                return $this->check($config, $schema, $database, $skipped);
            }

            [$bucket, $key, $bytes, $sha256] = $this->inputs();
            $this->refuseDataWithoutReplace($schema, $skipped);
        } catch (DataLoadRefused $refused) {
            return $this->refused($refused->getMessage());
        } catch (Throwable $unexpected) {
            return $this->refused((new ReflectionClass($unexpected))->getShortName().': '.self::withoutLiterals($unexpected->getMessage()));
        }

        $path = rtrim((string) ($config->get('moonrise.data.directory') ?: sys_get_temp_dir()), '/').'/moonrise-data-load-'.bin2hex(random_bytes(8)).'.sql.gz';
        $changed = false;
        $loaded = ['created' => [], 'inDump' => 0];

        try {
            [$bytes, $written] = $this->laravel->make(ObjectDownload::class)->download($bucket, $key, $path, $bytes, $sha256, fn (int $read, int $of) => $this->progress('downloading', ['read' => $read, 'of' => $of]));
            $facts = $this->examined($path, $bytes);
            $loaded['inDump'] = count($facts['tables']);
            $this->refuseStoredProgramsTheServerRefuses($schema, $facts['programs']);
            $this->refuseDataWithoutReplace($schema, $skipped);

            $changed = true;
            $this->progress('dropping', ['tables' => count($schema->tables())], force: true);
            $schema->dropEverything();
            [$inserted, $skippedInserts, $statements] = $this->load($schema, $path, $bytes, $facts['statements'], $skipped, $loaded['created']);
            $counts = $schema->counts();
        } catch (DataLoadRefused $refused) {
            return $changed ? $this->failed($refused->getMessage(), $loaded) : $this->refused($refused->getMessage());
        } catch (Throwable $unexpected) {
            $reason = (new ReflectionClass($unexpected))->getShortName().': '.self::withoutLiterals($unexpected->getMessage());

            return $changed ? $this->failed($reason, $loaded) : $this->refused($reason);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $tables = [];

        foreach (array_unique([...array_keys($counts), ...array_keys($inserted)]) as $table) {
            $tables[$table] = ['inserted' => $inserted[$table] ?? 0, 'count' => $counts[$table] ?? null, 'source' => $facts['trailer']->counts[$table] ?? null];
        }

        ksort($tables, SORT_STRING);
        ksort($skippedInserts, SORT_STRING);
        $matches = array_filter($tables, fn (array $each): bool => $each['inserted'] !== $each['count']) === [];

        $this->result('loaded', [
            'targetChanged' => true,
            'bytes' => $bytes,
            'sha256' => $written,
            'statements' => $statements,
            'seconds' => (int) round(microtime(true) - $started),
            'mode' => $facts['trailer']->mode,
            'sourceVersion' => $facts['trailer']->sourceVersion,
            'matches' => $matches,
            'tables' => $tables,
            'skippedInserts' => $skippedInserts,
        ]);
        $this->info(sprintf('Loaded %d tables into %s (%d statements). %s', count($tables), $this->resource, $statements, $matches ? 'Every count matches.' : 'Some counts differ: see the result line.'));

        return self::SUCCESS;
    }

    /**
     * The binding's own connection, connected, with its current database checked.
     *
     * @return array{TargetSchema, string}
     *
     * @throws DataLoadRefused
     */
    private function target(Config $config, ConnectionResolverInterface $databases): array
    {
        try {
            $binding = ResourceBindings::fromEnvironment(getenv())->databases[$this->resource] ?? null;
        } catch (Throwable) {
            throw new DataLoadRefused('this workload\'s database bindings cannot be read');
        }

        if ($binding === null) {
            throw new DataLoadRefused("this workload has no binding for {$this->resource}");
        }

        $this->secrets[] = $binding['password'];

        if ($binding['driver'] !== 'mysql') {
            throw new DataLoadRefused("{$this->resource} is a {$binding['driver']} database: Moonrise loads into MySQL only");
        }

        $entry = $config->get("database.connections.{$this->resource}");

        if (! is_array($entry) || ($entry['driver'] ?? null) !== 'mysql' || isset($entry['read']) || isset($entry['write'])) {
            throw new DataLoadRefused("database.connections.{$this->resource} is the app's own entry, not Moonrise's binding for {$this->resource}");
        }

        $connection = $databases->connection($this->resource);
        $reaches = [(string) $connection->getConfig('host'), (string) $connection->getConfig('port'), (string) $connection->getConfig('database'), (string) $connection->getConfig('username')];

        if ($reaches !== [$binding['host'], $binding['port'], $binding['database'], $binding['username']]) {
            throw new DataLoadRefused("database.connections.{$this->resource} is the app's own entry, not Moonrise's binding for {$this->resource}");
        }

        try {
            return [new TargetSchema($connection->getPdo(), $binding['database']), $binding['database']];
        } catch (DataLoadRefused $refused) {
            throw $refused;
        } catch (Throwable $unreachable) {
            throw new DataLoadRefused("cannot connect to {$this->resource}: ".self::withoutLiterals($unreachable->getMessage()));
        }
    }

    /**
     * @param  list<string>  $skipped
     */
    private function check(Config $config, TargetSchema $schema, string $database, array $skipped): int
    {
        $holding = $schema->holdingRows();
        $ignored = array_values(array_unique([...self::EMPTY_ANYWAY, ...$skipped]));
        $withRows = self::withRows($holding, $ignored);
        $free = @disk_free_space((string) ($config->get('moonrise.data.directory') ?: sys_get_temp_dir()));

        $this->result('checked', [
            'database' => $database,
            'serverVersion' => $schema->serverVersion(),
            'runtime' => RuntimeVersion::installed(),
            'empty' => $withRows === [],
            'tablesWithRows' => $withRows,
            'tables' => $holding,
            'views' => array_keys(array_filter($schema->tables(), fn (string $type): bool => $type === 'view')),
            'ignored' => $ignored,
            'storedProgramsAllowed' => ! $schema->refusesStoredPrograms(),
            'freeBytes' => $free === false ? null : (int) $free,
        ]);
        $this->info($withRows === [] ? "{$this->resource} holds no data." : "{$this->resource} holds data in ".count($withRows).' tables.');

        return self::SUCCESS;
    }

    /**
     * @return array{string, string, ?int, ?string} the bucket, the key, and the size and SHA-256 when the dump reported them
     *
     * @throws DataLoadRefused
     */
    private function inputs(): array
    {
        $bucket = (string) $this->option('bucket');
        $key = (string) $this->option('key');

        if ($bucket === '') {
            throw new DataLoadRefused('--bucket must name the transfer bucket');
        }

        if (! str_starts_with($key, self::KEY_PREFIX) || strlen($key) === strlen(self::KEY_PREFIX) || str_contains($key, '..')) {
            throw new DataLoadRefused('--key must name the copy under '.self::KEY_PREFIX);
        }

        $bytes = $this->option('bytes') === null ? null : (string) $this->option('bytes');

        if ($bytes !== null && (! ctype_digit($bytes) || (int) $bytes < 1)) {
            throw new DataLoadRefused('--bytes must be the copy\'s size in bytes');
        }

        $sha256 = $this->option('sha256') === null ? null : strtolower((string) $this->option('sha256'));

        if ($sha256 !== null && preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
            throw new DataLoadRefused('--sha256 must be the copy\'s SHA-256, 64 hexadecimal characters');
        }

        return [$bucket, $key, $bytes === null ? null : (int) $bytes, $sha256];
    }

    /**
     * R13: the server would refuse the first trigger or routine halfway through the load, after the drop; say so
     * before it. The copy's kinds come from the read-through before the drop (the trailer is the file's last line, so
     * reading it is that same pass).
     *
     * @param  array<string, int>  $programs  kind => how many the copy creates
     *
     * @throws DataLoadRefused
     */
    private function refuseStoredProgramsTheServerRefuses(TargetSchema $schema, array $programs): void
    {
        if (array_intersect_key($programs, array_flip(self::NEEDS_TRUSTED_CREATORS)) === [] || ! $schema->refusesStoredPrograms()) {
            return;
        }

        throw new DataLoadRefused(self::STORED_PROGRAMS_REFUSED);
    }

    /**
     * @param  list<string>  $skipped
     *
     * @throws DataLoadRefused when the database holds data and --replace is absent
     */
    private function refuseDataWithoutReplace(TargetSchema $schema, array $skipped): void
    {
        if ($this->option('replace')) {
            return;
        }

        $withRows = self::withRows($schema->holdingRows(), [...self::EMPTY_ANYWAY, ...$skipped]);

        if ($withRows !== []) {
            $this->refusedFor = $withRows;
            $named = implode(', ', array_slice($withRows, 0, 10)).(count($withRows) > 10 ? ' and '.(count($withRows) - 10).' more tables' : '');

            throw new DataLoadRefused("{$this->resource} already holds data ({$named}): run with --replace to replace it");
        }
    }

    /**
     * The whole copy read once, nothing run: gzip intact, every statement ended, both closing lines present, and what
     * comes before the trailer exactly what the trailer fingerprints (R15).
     *
     * @return array{statements: int, tables: list<string>, programs: array<string, int>, trailer: DumpTrailer}
     *
     * @throws DataLoadRefused
     */
    private function examined(string $path, int $bytes): array
    {
        $lines = new GzipLines($path);
        $content = new FingerprintedLines($lines);
        $reader = new StatementReader($content);
        $statements = 0;
        $tables = [];
        $programs = [];

        foreach ($reader->statements() as $statement) {
            $statements++;

            if ($statement['createTable'] !== null) {
                $tables[$statement['createTable']] = true;
            }

            if ($statement['program'] !== null) {
                $programs[$statement['program']] = ($programs[$statement['program']] ?? 0) + 1;
            }

            $this->progress('verifying', ['read' => $lines->position(), 'of' => $bytes]);
        }

        if ($reader->leftover() !== '') {
            throw new DataLoadRefused('the copy is incomplete: its last statement never ends');
        }

        $trailer = DumpTrailer::closing($reader->closingComments());
        $trailer->verifyContent($content->bytes(), $content->sha256());

        return ['statements' => $statements, 'tables' => array_keys($tables), 'programs' => $programs, 'trailer' => $trailer];
    }

    /**
     * Runs every statement but the skipped tables' INSERTs.
     *
     * @param  list<string>  $skipped
     * @param  list<string>  $created  filled with the tables created so far, for a failure's words
     * @return array{array<string, int>, array<string, int>, int} rows inserted per table, INSERTs skipped per table, statements run
     *
     * @throws DataLoadRefused naming the statement that failed
     */
    private function load(TargetSchema $schema, string $path, int $bytes, int $total, array $skipped, array &$created): array
    {
        $lines = new GzipLines($path);
        $inserted = [];
        $skippedInserts = [];
        $number = 0;
        $run = 0;

        foreach ((new StatementReader($lines))->statements() as $statement) {
            $number++;
            $table = $statement['insertInto'];

            if ($table !== null && in_array($table, $skipped, true)) {
                $skippedInserts[$table] = ($skippedInserts[$table] ?? 0) + 1;

                continue;
            }

            try {
                $rows = $schema->run($statement['sql']);
            } catch (PDOException $failed) {
                $info = $failed->errorInfo ?? [];

                throw new DataLoadRefused(sprintf('statement %d of %d (%s) failed: MySQL error %s (%s): %s', $number, $total, self::described($statement), $info[1] ?? '?', $info[0] ?? $failed->getCode(), $this->scrubbed(self::withoutLiterals((string) ($info[2] ?? $failed->getMessage())))));
            }

            $run++;

            if ($table !== null) {
                $inserted[$table] = ($inserted[$table] ?? 0) + $rows;
            }

            if ($statement['createTable'] !== null) {
                $created[] = $statement['createTable'];
            }

            $this->progress('loading', ['read' => $lines->position(), 'of' => $bytes, 'table' => $table ?? $statement['createTable'], 'statements' => $number, 'of_statements' => $total]);
        }

        return [$inserted, $skippedInserts, $run];
    }

    /**
     * Every database queue connection's table, the database cache stores' lock tables, and cache_locks.
     *
     * @return list<string>
     */
    private static function skippedTables(Config $config): array
    {
        $tables = self::ALWAYS_SKIPPED;

        foreach ((array) $config->get('queue.connections', []) as $queue) {
            if (is_array($queue) && ($queue['driver'] ?? null) === 'database') {
                $tables[] = (string) ($queue['table'] ?? 'jobs');
            }
        }

        foreach ((array) $config->get('cache.stores', []) as $store) {
            if (is_array($store) && ($store['driver'] ?? null) === 'database') {
                $tables[] = (string) ($store['lock_table'] ?? 'cache_locks');
            }
        }

        $tables = array_values(array_unique($tables));
        sort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * @param  array<string, bool>  $holding
     * @param  list<string>  $ignored
     * @return list<string>
     */
    private static function withRows(array $holding, array $ignored): array
    {
        return array_values(array_filter(array_keys(array_filter($holding)), fn (string $table): bool => ! in_array($table, $ignored, true)));
    }

    /** @param array{sql: string, insertInto: ?string, createTable: ?string, program: ?string} $statement */
    private static function described(array $statement): string
    {
        if ($statement['insertInto'] !== null) {
            return "INSERT INTO {$statement['insertInto']}";
        }

        if ($statement['createTable'] !== null) {
            return "CREATE TABLE {$statement['createTable']}";
        }

        return preg_match('/^\s*(?:\/\*!\d+\s*)?([A-Za-z]+(?:\s+[A-Za-z]+)?)/', $statement['sql'], $words) === 1 ? strtoupper($words[1]) : 'a statement';
    }

    /** A MySQL message with every quoted literal replaced, so no value from the data reaches a log. */
    private static function withoutLiterals(string $message): string
    {
        return mb_strimwidth((string) preg_replace(['/\'(?:[^\'\\\\]|\\\\.)*\'/s', '/"(?:[^"\\\\]|\\\\.)*"/s'], ["'?'", '"?"'], $message), 0, 400, '...');
    }

    /** Never the password. */
    private function scrubbed(string $text): string
    {
        foreach ($this->secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        return $text;
    }

    /** @param array<string, mixed> $fields */
    private function progress(string $phase, array $fields, bool $force = false): void
    {
        $now = microtime(true);

        if (! $force && $now - $this->lastProgress < (float) $this->laravel['config']->get('moonrise.data.progress_seconds', 5)) {
            return;
        }

        $this->lastProgress = $now;
        $this->log->write('data-load', ['phase' => $phase, 'resource' => $this->resource, ...$fields]);
    }

    /** @param array<string, mixed> $fields */
    private function result(string $outcome, array $fields): void
    {
        $this->log->write('data-load', ['phase' => 'result', 'resource' => $this->resource, 'outcome' => $outcome, ...$fields]);
    }

    private function refused(string $reason): int
    {
        $reason = $this->scrubbed($reason);
        $this->error("Nothing in {$this->resource} changed: {$reason}");
        $this->result('refused', ['targetChanged' => false, 'reason' => $reason, ...($this->refusedFor === [] ? [] : ['tablesWithRows' => $this->refusedFor])]);

        return self::EXIT_REFUSED;
    }

    /** @param array{created: list<string>, inDump: int} $loaded */
    private function failed(string $reason, array $loaded): int
    {
        $reason = $this->scrubbed($reason);
        $tablesLoaded = count(array_unique($loaded['created']));
        $this->error("{$this->resource} is partly copied ({$tablesLoaded} of {$loaded['inDump']} tables): {$reason}");
        $this->result('failed', ['targetChanged' => true, 'reason' => $reason, 'tablesLoaded' => $tablesLoaded, 'tablesInDump' => $loaded['inDump']]);

        return self::FAILURE;
    }
}
