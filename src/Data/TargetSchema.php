<?php

// The MySQL schema moonrise:data:load replaces (R90), seen through the connection's own current database only: every
// listing is SHOW FULL TABLES (the current schema, never the server's other databases), and it refuses a connection
// whose current database is not the one its binding names, or is one of MySQL's own. It reads which tables hold a
// row (SELECT 1 ... LIMIT 1, never a full count), drops every table and view, runs the dump's statements, and counts
// every table's rows (SELECT COUNT(*)) once the load is done.

namespace Moonrise\Runtime\Data;

use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use PDO;

final readonly class TargetSchema
{
    private const array SYSTEM_SCHEMAS = ['mysql', 'sys', 'information_schema', 'performance_schema'];

    /**
     * @throws DataLoadRefused when the connection's current database is not $database
     */
    public function __construct(private PDO $pdo, string $database)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $current = $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        if (! is_string($current) || $current === '' || $current !== $database || in_array(strtolower($current), self::SYSTEM_SCHEMAS, true)) {
            throw new DataLoadRefused("the connection's current database is not {$database}");
        }
    }

    public function serverVersion(): string
    {
        return (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
    }

    /**
     * Every table and view in the current database, by name.
     *
     * @return array<string, 'table'|'view'>
     */
    public function tables(): array
    {
        $tables = [];

        foreach ($this->pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
            $tables[(string) $name] = $type === 'VIEW' ? 'view' : 'table';
        }

        ksort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * Whether each table holds at least one row; views are left out.
     *
     * @return array<string, bool>
     */
    public function holdingRows(): array
    {
        $holding = [];

        foreach (array_keys(array_filter($this->tables(), fn (string $type): bool => $type === 'table')) as $table) {
            $holding[$table] = $this->pdo->query('SELECT 1 FROM '.self::quoted($table).' LIMIT 1')->fetchColumn() !== false;
        }

        return $holding;
    }

    /**
     * Drops every view and table, foreign keys unchecked for this session (the dump turns them off again itself).
     *
     * @return int how many were dropped
     */
    public function dropEverything(): int
    {
        $tables = $this->tables();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');

        foreach ($tables as $name => $type) {
            $this->pdo->exec(($type === 'view' ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ').self::quoted($name));
        }

        return count($tables);
    }

    /**
     * Whether the server would refuse a trigger, routine or event from this user (R13): with binary logging on and
     * log_bin_trust_function_creators off, MySQL wants SUPER, which RDS never grants (error 1419).
     */
    public function refusesStoredPrograms(): bool
    {
        $settings = $this->pdo->query('SELECT @@GLOBAL.log_bin, @@GLOBAL.log_bin_trust_function_creators')->fetch(PDO::FETCH_NUM);

        return (int) $settings[0] === 1 && (int) $settings[1] === 0;
    }

    /** Runs one statement of the dump; the rows it changed (an INSERT's rows inserted). */
    public function run(string $statement): int
    {
        return (int) $this->pdo->exec($statement);
    }

    /**
     * Every table's row count; views are left out.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];

        foreach (array_keys(array_filter($this->tables(), fn (string $type): bool => $type === 'table')) as $table) {
            $counts[$table] = (int) $this->pdo->query('SELECT COUNT(*) FROM '.self::quoted($table))->fetchColumn();
        }

        return $counts;
    }

    private static function quoted(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
