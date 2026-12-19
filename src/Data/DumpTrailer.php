<?php

// The closing lines a Moonrise dump ends with (R90, R15): the one format both sides follow. The dump script the control
// plane generates (Importers/LaravelCloud/DataMove/DumpScript) writes it; moonrise:data:load reads it, and checks the
// copy against it, before it changes anything. The uncompressed dump is:
//   1. mysqldump's own output, unchanged, whose last line is "-- Dump completed on <date>" ("-- Dump completed" with
//      --skip-dump-date): proof mysqldump reached its end;
//   2. then exactly one more line, the dump's last:
//        -- moonrise-dump {"format":2,"mode":"rehearsal","sourceVersion":"8.0.36","contentBytes":3758096384,"contentSha256":"9f86d0...","counts":{"users":1204}}
//      that is the 17 bytes "-- moonrise-dump " (one space after "dump"), one JSON object on one line
//      (json_encode with JSON_UNESCAPED_SLASHES, never pretty-printed), then "\n". Its keys, in this order:
//        format         2 (an integer). A change to any key below is a new number; this runtime reads only 2.
//        mode           "rehearsal" or "cutover", as the move was started.
//        sourceVersion  the source server's SELECT VERSION(), or null.
//        contentBytes   how many bytes come before the trailer line: exactly mysqldump's output, uncompressed (what
//                       the first gzip member decompresses to), the "-- Dump completed" line and its "\n" included.
//        contentSha256  the SHA-256 of those same bytes, 64 lower-case hex characters.
//        counts         {"<table>": <rows>, ...}: every base table's row count on the source, read after mysqldump
//                       finished, in a START TRANSACTION READ ONLY session (an empty object when it has no tables).
//      Further keys may follow; the loader ignores them.
// Nothing but blank lines may come after the trailer. The file is gzip: mysqldump's output piped through gzip -1 as
// one member, with the trailer line gzipped as a second member appended to the same file (gzencode($line)), or both in
// one member; concatenated members read as one stream (GzipLines). The loader always checks contentBytes and
// contentSha256 in its one read of the copy before anything is dropped (FingerprintedLines), so the trailer alone
// proves the copy whole; a whole-file size and SHA-256, when the dump reported them (--bytes, --sha256), are checked
// on the download as well.

namespace Moonrise\Runtime\Data;

use JsonException;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;

final readonly class DumpTrailer
{
    public const string PREFIX = '-- moonrise-dump ';

    /** mysqldump's own last line starts with this. */
    public const string COMPLETED = '-- Dump completed';

    public const int FORMAT = 2;

    public const array MODES = ['rehearsal', 'cutover'];

    /**
     * @param  'rehearsal'|'cutover'  $mode
     * @param  int  $contentBytes  the bytes before the trailer line, uncompressed
     * @param  string  $contentSha256  their SHA-256, lower-case hex
     * @param  array<string, int>  $counts  table => rows on the source
     */
    public function __construct(
        public string $mode,
        public ?string $sourceVersion,
        public int $contentBytes,
        public string $contentSha256,
        public array $counts,
    ) {
        if (! in_array($mode, self::MODES, true) || $contentBytes < 0 || preg_match('/^[0-9a-f]{64}$/D', $contentSha256) !== 1) {
            throw new DataLoadRefused('the copy\'s moonrise-dump trailer cannot be read');
        }

        foreach ($counts as $rows) {
            if (! is_int($rows) || $rows < 0) {
                throw new DataLoadRefused('the copy\'s moonrise-dump trailer cannot be read');
            }
        }
    }

    /** The trailer line, with its newline, exactly as the dump writes it. */
    public function line(): string
    {
        return self::PREFIX.json_encode([
            'format' => self::FORMAT,
            'mode' => $this->mode,
            'sourceVersion' => $this->sourceVersion,
            'contentBytes' => $this->contentBytes,
            'contentSha256' => $this->contentSha256,
            'counts' => (object) $this->counts,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * The trailer from the comment lines after the dump's last statement: mysqldump's last line, then the trailer as
     * the very last line.
     *
     * @param  list<string>  $closingComments  as StatementReader::closingComments() gives them (blank lines dropped)
     *
     * @throws DataLoadRefused when either line is missing or the trailer cannot be read
     */
    public static function closing(array $closingComments): self
    {
        $last = $closingComments === [] ? '' : rtrim($closingComments[array_key_last($closingComments)]);

        if (! str_starts_with($last, self::PREFIX)) {
            throw new DataLoadRefused('the copy is incomplete: it has no moonrise-dump trailer');
        }

        $beforeLast = count($closingComments) > 1 ? rtrim($closingComments[count($closingComments) - 2]) : '';

        if (! str_starts_with($beforeLast, self::COMPLETED)) {
            throw new DataLoadRefused('the copy is incomplete: mysqldump did not reach its end');
        }

        return self::fromLine($last);
    }

    /**
     * @throws DataLoadRefused
     */
    public static function fromLine(string $line): self
    {
        if (! str_starts_with($line, self::PREFIX)) {
            throw new DataLoadRefused('the copy is incomplete: it has no moonrise-dump trailer');
        }

        try {
            $fields = json_decode(substr($line, strlen(self::PREFIX)), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DataLoadRefused('the copy\'s moonrise-dump trailer cannot be read');
        }

        if (! is_array($fields) || ! is_int($fields['format'] ?? null)) {
            throw new DataLoadRefused('the copy\'s moonrise-dump trailer cannot be read');
        }

        if ($fields['format'] !== self::FORMAT) {
            throw new DataLoadRefused("the copy's moonrise-dump trailer is format {$fields['format']}: this runtime reads format ".self::FORMAT);
        }

        $sourceVersion = $fields['sourceVersion'] ?? null;

        if (! is_string($fields['mode'] ?? null) || ! is_int($fields['contentBytes'] ?? null) || ! is_string($fields['contentSha256'] ?? null) || ! is_array($fields['counts'] ?? null) || ($sourceVersion !== null && ! is_string($sourceVersion))) {
            throw new DataLoadRefused('the copy\'s moonrise-dump trailer cannot be read');
        }

        return new self($fields['mode'], $sourceVersion, $fields['contentBytes'], $fields['contentSha256'], array_combine(array_map('strval', array_keys($fields['counts'])), array_values($fields['counts'])));
    }

    /**
     * @throws DataLoadRefused when the bytes read before the trailer are not the ones it describes
     */
    public function verifyContent(int $bytes, string $sha256): void
    {
        if ($bytes !== $this->contentBytes) {
            throw new DataLoadRefused("the copy does not match its trailer: {$bytes} bytes come before it, the trailer says {$this->contentBytes}");
        }

        if (! hash_equals($this->contentSha256, $sha256)) {
            throw new DataLoadRefused('the copy does not match its trailer: the SHA-256 of what comes before it differs');
        }
    }
}
