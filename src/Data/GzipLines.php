<?php

// The lines of a gzip file (R90's dump), read through zlib's own checks: each member's CRC and length are verified as
// it ends, a damaged member stops with "damaged", and a file whose last member never reaches its end stops with "ends
// early". PHP's gzopen/gzgets would instead stop quietly at a bad CRC or a cut, and a load would take a shorter dump
// for a whole one. Several members back to back (mysqldump's output, then the trailer appended as its own member)
// read as one stream. Each line comes with its "\n"; the last without one when the file has none.

namespace Moonrise\Runtime\Data;

use Generator;
use IteratorAggregate;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;

/** @implements IteratorAggregate<int, string> */
final class GzipLines implements IteratorAggregate
{
    /** Compressed bytes read so far. */
    private int $position = 0;

    public function __construct(
        private readonly string $path,
        private readonly int $chunkBytes = 1 << 20,
    ) {}

    /** The compressed bytes read so far, for progress against the file's size. */
    public function position(): int
    {
        return $this->position;
    }

    /**
     * @return Generator<int, string>
     *
     * @throws DataLoadRefused when the file is damaged, cut, or cannot be opened
     */
    public function getIterator(): Generator
    {
        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            throw new DataLoadRefused('the downloaded copy cannot be opened');
        }

        $this->position = 0;
        $pending = '';
        $member = null;
        $memberStart = 0;

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, $this->chunkBytes);

                if ($chunk === false) {
                    throw new DataLoadRefused('the downloaded copy cannot be read');
                }

                $chunkStart = $this->position;
                $this->position += strlen($chunk);

                while ($chunk !== '') {
                    $member ??= inflate_init(ZLIB_ENCODING_GZIP);
                    $output = @inflate_add($member, $chunk, ZLIB_SYNC_FLUSH);

                    if ($output === false) {
                        throw new DataLoadRefused('the copy is damaged: its gzip data does not check out');
                    }

                    $pending .= $output;

                    if (inflate_get_status($member) !== ZLIB_STREAM_END) {
                        break;
                    }

                    // This member ended inside the chunk: whatever follows it starts the next member.
                    $memberEnd = $memberStart + inflate_get_read_len($member);
                    $chunk = (string) substr($chunk, $memberEnd - $chunkStart);
                    $chunkStart = $memberStart = $memberEnd;
                    $member = null;
                }

                if (str_contains($pending, "\n")) {
                    $lines = explode("\n", $pending);
                    $pending = array_pop($lines);

                    foreach ($lines as $line) {
                        yield $line."\n";
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        if ($member !== null || $this->position === 0) {
            throw new DataLoadRefused('the copy ends early: its gzip stream is cut');
        }

        if ($pending !== '') {
            yield $pending;
        }
    }
}
