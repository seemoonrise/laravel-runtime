<?php

// Unit tests for DumpTrailer (R90, R15), the closing lines both sides of a data move follow: the format 2 trailer line
// round-trips with the fingerprint of everything before it, a dump whose closing comments lack mysqldump's "-- Dump
// completed" line or the trailer as its last line reads as incomplete, a trailer of another format or with a malformed
// fingerprint is refused, and content that differs from the fingerprint is refused, in words.

namespace Moonrise\Runtime\Tests\Unit\Data;

use Moonrise\Runtime\Data\DumpTrailer;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DumpTrailerTest extends TestCase
{
    private const string SHA = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    #[Test]
    public function the_trailer_line_round_trips(): void
    {
        $trailer = new DumpTrailer('cutover', '8.0.36', 3758096384, self::SHA, ['users' => 1204, 'orders' => 0, 'we`ird' => 3]);

        $line = $trailer->line();
        $read = DumpTrailer::fromLine(rtrim($line, "\n"));

        $this->assertSame('-- moonrise-dump {"format":2,"mode":"cutover","sourceVersion":"8.0.36","contentBytes":3758096384,"contentSha256":"'.self::SHA.'","counts":{"users":1204,"orders":0,"we`ird":3}}'."\n", $line);
        $this->assertEquals($trailer, $read);
    }

    #[Test]
    public function a_dump_that_ends_with_mysqldumps_last_line_and_the_trailer_is_complete(): void
    {
        $trailer = DumpTrailer::closing(['-- Dump completed on 2026-12-19 21:40:00', '-- moonrise-dump {"format":2,"mode":"rehearsal","sourceVersion":null,"contentBytes":12,"contentSha256":"'.self::SHA.'","counts":{"users":2},"later":"ignored"}']);

        $this->assertSame(['rehearsal', null, 12, self::SHA, ['users' => 2]], [$trailer->mode, $trailer->sourceVersion, $trailer->contentBytes, $trailer->contentSha256, $trailer->counts]);
    }

    #[Test]
    public function mysqldumps_dateless_last_line_counts_too(): void
    {
        $this->assertSame('rehearsal', DumpTrailer::closing(['--', '-- Dump completed', (new DumpTrailer('rehearsal', null, 0, self::SHA, []))->line()])->mode);
    }

    #[Test]
    public function content_that_matches_the_fingerprint_passes(): void
    {
        (new DumpTrailer('rehearsal', null, 4, hash('sha256', 'abc;'), []))->verifyContent(4, hash('sha256', 'abc;'));

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function otherContent(): array
    {
        return [
            'another length' => [5, hash('sha256', 'abc;'), 'the copy does not match its trailer: 5 bytes come before it, the trailer says 4'],
            'another SHA-256' => [4, hash('sha256', 'abd;'), 'the copy does not match its trailer: the SHA-256 of what comes before it differs'],
        ];
    }

    #[Test]
    #[DataProvider('otherContent')]
    public function content_that_differs_from_the_fingerprint_is_refused(int $bytes, string $sha256, string $reason): void
    {
        $this->expectExceptionObject(new DataLoadRefused($reason));

        (new DumpTrailer('rehearsal', null, 4, hash('sha256', 'abc;'), []))->verifyContent($bytes, $sha256);
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function incomplete(): array
    {
        $trailer = rtrim((new DumpTrailer('rehearsal', '8.0.36', 10, self::SHA, ['users' => 1]))->line());
        $fields = '"mode":"rehearsal","sourceVersion":null,"contentBytes":10,"contentSha256":"'.self::SHA.'","counts":{}';

        return [
            'nothing after the last statement' => [[], 'the copy is incomplete: it has no moonrise-dump trailer'],
            'no trailer' => [['-- Dump completed on 2026-12-19 21:40:00'], 'the copy is incomplete: it has no moonrise-dump trailer'],
            'no Dump completed line' => [[$trailer], 'the copy is incomplete: mysqldump did not reach its end'],
            'the trailer before mysqldump\'s last line' => [[$trailer, '-- Dump completed on 2026-12-19 21:40:00'], 'the copy is incomplete: it has no moonrise-dump trailer'],
            'unreadable JSON' => [['-- Dump completed', '-- moonrise-dump {"format":2,'], 'the copy\'s moonrise-dump trailer cannot be read'],
            'format 1, without a fingerprint' => [['-- Dump completed', '-- moonrise-dump {"format":1,"mode":"rehearsal","sourceVersion":null,"counts":{}}'], 'the copy\'s moonrise-dump trailer is format 1: this runtime reads format 2'],
            'an unknown mode' => [['-- Dump completed', '-- moonrise-dump {"format":2,'.str_replace('rehearsal', 'live', $fields).'}'], 'the copy\'s moonrise-dump trailer cannot be read'],
            'no fingerprint' => [['-- Dump completed', '-- moonrise-dump {"format":2,"mode":"rehearsal","sourceVersion":null,"counts":{}}'], 'the copy\'s moonrise-dump trailer cannot be read'],
            'a fingerprint that is not hex' => [['-- Dump completed', '-- moonrise-dump {"format":2,'.str_replace(self::SHA, strtoupper(self::SHA), $fields).'}'], 'the copy\'s moonrise-dump trailer cannot be read'],
            'a length that is not a number' => [['-- Dump completed', '-- moonrise-dump {"format":2,'.str_replace('"contentBytes":10', '"contentBytes":"10"', $fields).'}'], 'the copy\'s moonrise-dump trailer cannot be read'],
            'counts that are not numbers' => [['-- Dump completed', '-- moonrise-dump {"format":2,'.str_replace('"counts":{}', '"counts":{"users":"many"}', $fields).'}'], 'the copy\'s moonrise-dump trailer cannot be read'],
        ];
    }

    /**
     * @param  list<string>  $closing
     */
    #[Test]
    #[DataProvider('incomplete')]
    public function a_dump_without_a_readable_trailer_after_both_closing_lines_is_refused(array $closing, string $reason): void
    {
        $this->expectException(DataLoadRefused::class);
        $this->expectExceptionMessage($reason);

        DumpTrailer::closing($closing);
    }
}
