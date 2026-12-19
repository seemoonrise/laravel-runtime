<?php

// Unit tests for FingerprintedLines (R15): the lines pass through unchanged while the size and SHA-256 of every byte
// before the trailer line are taken, the trailer and the blank lines after it left out, and a line that only starts
// like the trailer but has content after it counted.

namespace Moonrise\Runtime\Tests\Unit\Data;

use LogicException;
use Moonrise\Runtime\Data\FingerprintedLines;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FingerprintedLinesTest extends TestCase
{
    #[Test]
    public function it_fingerprints_everything_before_the_trailer_and_passes_every_line_on(): void
    {
        $content = "INSERT INTO `t` VALUES (1);\n\n-- Dump completed on 2026-12-19 21:40:00\n";
        $lines = ["INSERT INTO `t` VALUES (1);\n", "\n", "-- Dump completed on 2026-12-19 21:40:00\n", "-- moonrise-dump {\"format\":2}\n", "\n", "\n"];

        $fingerprinted = new FingerprintedLines($lines);

        $this->assertSame($lines, iterator_to_array($fingerprinted, false));
        $this->assertSame([strlen($content), hash('sha256', $content)], [$fingerprinted->bytes(), $fingerprinted->sha256()]);
    }

    #[Test]
    public function a_line_that_only_starts_like_the_trailer_is_content_when_more_follows(): void
    {
        $lines = ["DELIMITER ;;\n", "-- moonrise-dump inside a trigger body\n", "\n", "END;;\n", '-- moonrise-dump {}'];

        $fingerprinted = new FingerprintedLines($lines);
        iterator_to_array($fingerprinted, false);

        $this->assertSame(hash('sha256', "DELIMITER ;;\n-- moonrise-dump inside a trigger body\n\nEND;;\n"), $fingerprinted->sha256());
    }

    #[Test]
    public function without_a_trailer_every_line_is_content(): void
    {
        $fingerprinted = new FingerprintedLines(["a;\n", 'b;']);
        iterator_to_array($fingerprinted, false);

        $this->assertSame([5, hash('sha256', "a;\nb;")], [$fingerprinted->bytes(), $fingerprinted->sha256()]);
    }

    #[Test]
    public function the_fingerprint_is_known_only_once_every_line_is_read(): void
    {
        $this->expectException(LogicException::class);

        (new FingerprintedLines(["a;\n"]))->sha256();
    }
}
