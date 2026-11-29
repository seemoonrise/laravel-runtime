<?php

// Runs `php artisan config:cache` in the app's directory with the merged environment, on containers only (M3-D26:
// at start, never at build, so the cached file holds this release's values). A failure stops the start. Its output
// is shown with every environment value of 6 or more characters masked (OutputMask), so an exception message cannot leak one.

namespace Moonrise\Runtime\Config;

use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Moonrise\Runtime\Logging\OutputMask;

final readonly class ConfigCache
{
    public function __construct(private string $workingDirectory) {}

    /** @param array<string, string> $environment */
    public function run(array $environment): void
    {
        [$exitCode, $output] = $this->artisan(['config:cache'], $environment);

        if ($exitCode === 0) {
            return;
        }

        throw ConfigLoadFailed::because(
            "php artisan config:cache failed (exit {$exitCode}):\n".(new OutputMask($environment))->apply(trim($output))
        );
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{0: int, 1: string}
     */
    private function artisan(array $arguments, array $environment): array
    {
        $process = proc_open(
            [PHP_BINARY, 'artisan', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->workingDirectory,
            $environment,
        );

        if (! is_resource($process)) {
            throw ConfigLoadFailed::because('could not start php artisan config:cache.');
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
