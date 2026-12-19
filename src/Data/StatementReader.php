<?php

// The statements of a mysqldump file (R90), from its lines, for moonrise:data:load to run one at a time. A statement
// ends where a line ends with the current delimiter: sound for mysqldump's output, which escapes every newline inside
// a value, so a multi-line CREATE stays whole and an extended INSERT whose strings hold ';' is one line. On top of that:
//   DELIMITER lines (mysqldump wraps triggers in DELIMITER ;;) change the delimiter and are never run (they are the
//     mysql client's, not the server's); a statement is yielded without its delimiter;
//   comment lines ("--") and blank lines between statements are skipped, and the comments after the last statement
//     are kept for DumpTrailer (mysqldump's "-- Dump completed" line and the moonrise-dump trailer); a comment inside a
//     statement (a trigger body) stays in it; MariaDB's "enable the sandbox mode" first line is skipped;
//   versioned comments (/*!40101 SET NAMES utf8mb4 */) are statements like any other: the server runs them;
//   a DEFINER clause (DEFINER=`root`@`localhost`, quoted any way) is stripped from a CREATE of a trigger, view, event or
//     routine, the first one only, so the object belongs to the loading user: RDS refuses another definer without
//     SUPER. Never from a CREATE TABLE or an INSERT, where the text can only be data.
// Each statement names the table it inserts into or creates, unquoted, so the loader can skip rows and count them, and
// the kind of object any other CREATE makes (trigger, procedure, function, event or view), so the loader can refuse
// stored programs a server with binary logging would refuse halfway through.

namespace Moonrise\Runtime\Data;

use Generator;

final class StatementReader
{
    private const string NAME = '(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';

    private const string INSERT = '/^INSERT\s+(?:IGNORE\s+)?INTO\s+'.self::NAME.'/i';

    private const string CREATE_TABLE = '/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'.self::NAME.'/i';

    /** A CREATE, bare or inside a versioned comment (/*!50003 CREATE*\/, /*!50001 CREATE ALGORITHM=...). */
    private const string CREATE = '/^(?:\/\*!\d+\s*)?CREATE\b/i';

    private const string USER_PART = '(?:`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[^\s@`\'"*\/]+)';

    private const string DEFINER = '/\s*\bDEFINER\s*=\s*'.self::USER_PART.'\s*@\s*'.self::USER_PART.'/i';

    /** The object a CREATE (its DEFINER already stripped) makes: the first of these words after CREATE. */
    private const string PROGRAM = '/^(?:\/\*!\d+\s*)?CREATE\b.*?\b(TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW)\b/is';

    private const string DELIMITER = '/^DELIMITER\s+(\S+)$/i';

    private const string SANDBOX = '/^\/\*M?!999999\\\\- enable the sandbox mode \*\/$/';

    /** @var list<string> the comment lines read since the last statement */
    private array $closing = [];

    private string $leftover = '';

    /** @param iterable<string> $lines each with its newline (GzipLines) */
    public function __construct(private readonly iterable $lines) {}

    /**
     * @return Generator<int, array{sql: string, insertInto: ?string, createTable: ?string, program: ?string}>
     */
    public function statements(): Generator
    {
        $delimiter = ';';
        $buffer = '';
        $this->closing = [];
        $this->leftover = '';

        foreach ($this->lines as $line) {
            if ($buffer === '') {
                $trimmed = trim($line);

                if ($trimmed === '') {
                    continue;
                }

                if (str_starts_with($trimmed, '--')) {
                    $this->closing[] = rtrim($line, "\r\n");

                    continue;
                }

                if (preg_match(self::DELIMITER, $trimmed, $found) === 1) {
                    $delimiter = $found[1];

                    continue;
                }

                if (preg_match(self::SANDBOX, $trimmed) === 1) {
                    continue;
                }
            }

            $buffer .= $line;

            if (! str_ends_with(rtrim($line), $delimiter)) {
                continue;
            }

            $sql = substr(rtrim($buffer), 0, -strlen($delimiter));
            $buffer = '';
            $this->closing = [];

            yield $this->statement($sql);
        }

        $this->leftover = trim($buffer);
    }

    /**
     * The comment lines after the last statement, as read (without their newlines), once statements() has finished.
     *
     * @return list<string>
     */
    public function closingComments(): array
    {
        return $this->closing;
    }

    /** Text after the last statement that never reached a delimiter: a cut dump. Empty when it ended cleanly. */
    public function leftover(): string
    {
        return $this->leftover;
    }

    /**
     * @return array{sql: string, insertInto: ?string, createTable: ?string, program: ?string}
     */
    private function statement(string $sql): array
    {
        $head = ltrim($sql);

        if (preg_match(self::INSERT, $head, $found) === 1) {
            return ['sql' => $sql, 'insertInto' => self::unquoted($found[1]), 'createTable' => null, 'program' => null];
        }

        if (preg_match(self::CREATE_TABLE, $head, $found) === 1) {
            return ['sql' => $sql, 'insertInto' => null, 'createTable' => self::unquoted($found[1]), 'program' => null];
        }

        if (preg_match(self::CREATE, $head) !== 1) {
            return ['sql' => $sql, 'insertInto' => null, 'createTable' => null, 'program' => null];
        }

        $sql = (string) preg_replace(self::DEFINER, '', $sql, 1);
        $program = preg_match(self::PROGRAM, substr(ltrim($sql), 0, 512), $found) === 1 ? strtolower($found[1]) : null;

        return ['sql' => $sql, 'insertInto' => null, 'createTable' => null, 'program' => $program];
    }

    private static function unquoted(string $name): string
    {
        return str_starts_with($name, '`') ? str_replace('``', '`', substr($name, 1, -1)) : $name;
    }
}
