<?php

// Integration test: LogLine works in a web process, where PHP defines no STDERR constant (it exists only in the CLI
// SAPI). M8's web-ready line is the first LogLine a web task writes, so a logger built for the CLI would break every
// HTTP request there. Run under php-cgi in CGI mode (as a web server starts it), the nearest non-CLI SAPI on hand,
// with LogLine loaded on its own: Composer's autoloader would load bref/laravel-bridge (a dev dependency here), which
// defines STDERR itself, and a container-only app has no Bref. Skipped when php-cgi is not installed.

namespace Moonrise\Runtime\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class LogLineUnderWebSapiTest extends TestCase
{
    #[Test]
    public function a_log_line_reaches_stderr_without_the_cli_constant(): void
    {
        $cgi = (new ExecutableFinder)->find('php-cgi');

        if ($cgi === null) {
            $this->markTestSkipped('php-cgi is not installed.');
        }

        $script = tempnam(sys_get_temp_dir(), 'moonrise-log-line-').'.php';
        file_put_contents($script, '<?php require '.var_export(dirname(__DIR__, 2).'/src/Logging/LogLine.php', true).'; echo defined("STDERR") ? "cli" : "web"; (new Moonrise\Runtime\Logging\LogLine)->write("probe", ["ok" => true]);');

        try {
            $process = new Process([$cgi], env: ['GATEWAY_INTERFACE' => 'CGI/1.1', 'REQUEST_METHOD' => 'GET', 'REDIRECT_STATUS' => '200', 'SCRIPT_FILENAME' => $script]);
            $process->run();
        } finally {
            unlink($script);
        }

        $body = trim(explode("\r\n\r\n", $process->getOutput(), 2)[1] ?? '');
        $this->assertSame('web', $body);
        $this->assertSame('{"moonrise":"probe","ok":true}', trim($process->getErrorOutput()));
    }
}
