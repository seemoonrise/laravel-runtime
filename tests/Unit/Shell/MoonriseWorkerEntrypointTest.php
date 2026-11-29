<?php

// Runs the bin/moonrise-worker shell suite (tests/Shell/moonrise-worker.test.sh) inside PHPUnit, so the entrypoint is
// checked with the rest of the package on every framework line, and reports any check that failed.

namespace Moonrise\Runtime\Tests\Unit\Shell;

use Moonrise\Runtime\Tests\Support\Processes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MoonriseWorkerEntrypointTest extends TestCase
{
    #[Test]
    public function every_entrypoint_check_passes(): void
    {
        $suite = dirname(__DIR__, 2).'/Shell/moonrise-worker.test.sh';
        // Every check the suite writes, read from the suite itself: a check that never ran is missing from "ok", and the
        // count can never go stale when checks are added.
        $written = preg_match_all('/^\s*check "/m', (string) file_get_contents($suite));
        $result = Processes::run(['/bin/bash', $suite], ['PATH' => (string) getenv('PATH'), 'TMPDIR' => sys_get_temp_dir()], dirname($suite), 180);

        preg_match_all('/^FAIL  (.+)$/m', $result['stdout'], $failed);
        $this->assertSame([], $failed[1], $result['stdout'].$result['stderr']);
        $this->assertGreaterThan(0, $written);
        $this->assertSame($written, preg_match_all('/^ok    /m', $result['stdout']), $result['stdout']);
        $this->assertSame(0, $result['exit']);
    }
}
