<?php

// Unit tests for GzipLines (R90): the dump's lines are read through zlib's own stream checks, so a damaged file (a bad
// CRC) or a cut one (no gzip end) is refused in words instead of read as a shorter dump, as PHP's gzgets would; a file
// of several gzip members (mysqldump's output, then the trailer line appended as its own member) reads as one stream.

namespace Moonrise\Runtime\Tests\Unit\Data;

use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use Moonrise\Runtime\Data\GzipLines;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GzipLinesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/moonrise-gzip-lines-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    #[Test]
    public function it_yields_every_line_with_its_newline_across_chunks(): void
    {
        $text = '';
        for ($row = 0; $row < 3000; $row++) {
            $text .= 'INSERT INTO `t` VALUES ('.$row.",'".bin2hex(random_bytes(20))."');\n";
        }
        $path = $this->file('one.gz', gzencode($text.'no newline at the end', 1));

        $lines = new GzipLines($path, chunkBytes: 4096);
        $read = iterator_to_array($lines, false);

        $this->assertCount(3001, $read);
        $this->assertSame($text.'no newline at the end', implode('', $read));
        $this->assertSame(filesize($path), $lines->position(), 'every compressed byte was read');
    }

    #[Test]
    public function several_gzip_members_read_as_one_stream(): void
    {
        $path = $this->file('members.gz', gzencode("a;\nb", 1).gzencode(";\n-- Dump completed\n", 9).gzencode("-- moonrise-dump {}\n", 1));

        $this->assertSame(["a;\n", "b;\n", "-- Dump completed\n", "-- moonrise-dump {}\n"], iterator_to_array(new GzipLines($path, chunkBytes: 7), false));
    }

    #[Test]
    public function a_damaged_file_is_refused(): void
    {
        $gzip = gzencode(str_repeat("INSERT INTO `t` VALUES (1);\n", 2000), 1);
        $gzip[strlen($gzip) - 6] = chr(ord($gzip[strlen($gzip) - 6]) ^ 0xFF);
        $path = $this->file('damaged.gz', $gzip);

        $this->expectException(DataLoadRefused::class);
        $this->expectExceptionMessage('the copy is damaged: its gzip data does not check out');

        iterator_to_array(new GzipLines($path), false);
    }

    #[Test]
    public function a_cut_file_is_refused(): void
    {
        $gzip = gzencode(str_repeat("INSERT INTO `t` VALUES (1);\n", 2000), 1);
        $path = $this->file('cut.gz', substr($gzip, 0, intdiv(strlen($gzip), 2)));

        $this->expectException(DataLoadRefused::class);
        $this->expectExceptionMessage('the copy ends early: its gzip stream is cut');

        iterator_to_array(new GzipLines($path), false);
    }

    #[Test]
    public function a_file_that_is_not_gzip_is_refused(): void
    {
        $path = $this->file('plain.sql', "INSERT INTO `t` VALUES (1);\n");

        $this->expectException(DataLoadRefused::class);
        $this->expectExceptionMessage('the copy is damaged: its gzip data does not check out');

        iterator_to_array(new GzipLines($path), false);
    }

    private function file(string $name, string $bytes): string
    {
        file_put_contents($this->directory.'/'.$name, $bytes);

        return $this->directory.'/'.$name;
    }
}
