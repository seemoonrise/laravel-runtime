<?php

// Test helper: SQLite's query grammar, writing a query's row lock as a trailing comment ("/* for update */"). SQLite has no row locks, so Laravel's own grammar drops lockForUpdate() from the SQL; with this one a test listening to the queries can see which reads would lock on MySQL or PostgreSQL.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

final class LockRevealingSQLiteGrammar extends SQLiteGrammar
{
    /**
     * @param  bool|string  $value
     */
    protected function compileLock(Builder $query, $value): string
    {
        return match (true) {
            $value === true => '/* for update */',
            $value === false => '/* lock in share mode */',
            default => '/* '.$value.' */',
        };
    }
}
