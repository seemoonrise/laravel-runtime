<?php

// The dump's lines passed on unchanged while their size and SHA-256 are taken (R15): every byte before the trailer
// line, as DumpTrailer's contentBytes and contentSha256 describe them. A line that starts like the trailer is held
// back, with any blank lines after it, until something else follows (then it was content after all, and is counted);
// whatever is still held at the end, the trailer and the blank lines after it, is left out.

namespace Moonrise\Runtime\Data;

use Generator;
use HashContext;
use IteratorAggregate;
use LogicException;

/** @implements IteratorAggregate<int, string> */
final class FingerprintedLines implements IteratorAggregate
{
    private ?int $bytes = null;

    private ?string $sha256 = null;

    /** @param iterable<string> $lines each with its newline (GzipLines) */
    public function __construct(private readonly iterable $lines) {}

    /**
     * @return Generator<int, string>
     */
    public function getIterator(): Generator
    {
        $hash = hash_init('sha256');
        $bytes = 0;
        $held = [];

        foreach ($this->lines as $line) {
            if (str_starts_with($line, DumpTrailer::PREFIX) || ($held !== [] && trim($line) === '')) {
                $held[] = $line;
            } else {
                foreach ([...$held, $line] as $content) {
                    self::count($hash, $bytes, $content);
                }

                $held = [];
            }

            yield $line;
        }

        $this->bytes = $bytes;
        $this->sha256 = hash_final($hash);
    }

    /** The bytes before the trailer, once every line has been read. */
    public function bytes(): int
    {
        return $this->bytes ?? throw new LogicException('the lines have not all been read');
    }

    /** Their SHA-256, lower-case hex, once every line has been read. */
    public function sha256(): string
    {
        return $this->sha256 ?? throw new LogicException('the lines have not all been read');
    }

    private static function count(HashContext $hash, int &$bytes, string $content): void
    {
        hash_update($hash, $content);
        $bytes += strlen($content);
    }
}
