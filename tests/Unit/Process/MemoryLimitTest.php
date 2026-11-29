<?php

// Unit tests for MemoryLimit: the `-d memory_limit=...` flags a queue-work worker needs so that PHP's own limit sits
// above queue:work's --memory restart threshold. One real-process test proves the real PHP binary accepts the flags
// and that a 200 MB allocation survives them (and dies without them), the failure seen in production.

namespace Moonrise\Runtime\Tests\Unit\Process;

use Moonrise\Runtime\Process\MemoryLimit;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MemoryLimitTest extends TestCase
{
    #[Test]
    #[TestWith([128, 160])]
    #[TestWith([768, 864])]
    #[TestWith([1536, 1728])]
    #[TestWith([3072, 3456])]
    #[TestWith([64, 96])]
    #[TestWith([1, 33])]
    public function the_wanted_limit_sits_above_the_threshold_by_an_eighth_and_at_least_32_mb(int $threshold, int $wanted): void
    {
        $this->assertSame($wanted, MemoryLimit::wantedMegabytes($threshold));
    }

    #[Test]
    public function a_lower_current_limit_gets_exactly_one_flag_pair(): void
    {
        $this->assertSame(['-d', 'memory_limit=864M'], MemoryLimit::flags(768, '128M'));
    }

    #[Test]
    public function the_default_threshold_wants_160(): void
    {
        $this->assertSame(['-d', 'memory_limit=160M'], MemoryLimit::flags(128, '128M'));
    }

    #[Test]
    #[TestWith(['-1'])]
    #[TestWith(['-2'])]
    #[TestWith(['1G'])]
    #[TestWith(['1g'])]
    #[TestWith(['2g'])]
    #[TestWith(['864M'])]
    #[TestWith(['865m'])]
    #[TestWith(['884736K'])]
    #[TestWith(['905969664'])]
    #[TestWith([' 1G '])]
    public function a_current_limit_that_is_unlimited_or_high_enough_adds_nothing(string $current): void
    {
        $this->assertSame([], MemoryLimit::flags(768, $current));
    }

    #[Test]
    #[TestWith(['863M'])]
    #[TestWith(['512m'])]
    #[TestWith(['128M'])]
    #[TestWith(['134217728'])]
    #[TestWith(['884735K'])]
    #[TestWith(['905969663'])]
    #[TestWith(['0'])]
    public function a_current_limit_below_the_wanted_one_is_raised(string $current): void
    {
        $this->assertSame(['-d', 'memory_limit=864M'], MemoryLimit::flags(768, $current));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['lots'])]
    #[TestWith(['1.5G'])]
    #[TestWith(['M'])]
    #[TestWith(['12MB'])]
    public function a_current_limit_that_cannot_be_read_gets_the_wanted_limit(string $current): void
    {
        $this->assertSame(['-d', 'memory_limit=864M'], MemoryLimit::flags(768, $current));
    }

    #[Test]
    public function a_current_limit_of_exactly_the_wanted_size_in_bytes_adds_nothing(): void
    {
        $this->assertSame([], MemoryLimit::flags(768, (string) (864 * 1024 * 1024)));
    }

    #[Test]
    public function php_accepts_the_flags_and_a_job_bigger_than_the_old_limit_survives_them(): void
    {
        $flags = MemoryLimit::flags(768, '128M');

        $this->assertSame(['-d', 'memory_limit=864M'], $flags);
        $this->assertSame(['864M', 0], $this->runPhp($flags, 'echo ini_get("memory_limit");'));
        $this->assertSame(['ok', 0], $this->runPhp($flags, '$big = str_repeat("x", 200 * 1024 * 1024); echo "ok";'));
    }

    #[Test]
    public function without_the_flags_the_same_job_dies_of_the_128m_limit(): void
    {
        [$output, $exit] = $this->runPhp(['-d', 'memory_limit=128M'], '$big = str_repeat("x", 200 * 1024 * 1024); echo "ok";');

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('Allowed memory size', $output);
    }

    /**
     * Runs the real PHP binary with the flags and a one-line script; returns its stdout plus stderr and exit code.
     *
     * @param  list<string>  $flags
     * @return array{0: string, 1: int}
     */
    private function runPhp(array $flags, string $script): array
    {
        $process = proc_open(
            [PHP_BINARY, '-n', ...$flags, '-d', 'display_errors=stderr', '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [trim($output), proc_close($process)];
    }
}
