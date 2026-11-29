<?php

// `moonrise-env exec -- <command> [args...]`, the image ENTRYPOINT on both targets (M3-D8):
//   1. no MOONRISE_CONFIG_* reference: run the command unchanged;
//   2. otherwise read every chunk in one GetParameters call (role credentials captured now, before any merge), check
//      the hash, and merge the bundle without overwriting anything;
//   3. containers only: `php artisan config:cache` with the merged environment (Lambda: Bref caches config itself,
//      and Moonrise's bref-ssm: references stay for Bref to resolve);
//   4. replace this process with the command.
// Any failure stops the start (fail closed). Output names variables, never a value.

namespace Moonrise\Runtime\Config;

use Moonrise\Runtime\Aws\Exceptions\RoleCredentialsMissing;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Moonrise\Runtime\Process\Exceptions\CommandNotStarted;
use Moonrise\Runtime\Process\ReplacesProcess;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class MoonriseEnv
{
    public const int EXIT_FAILED = 1;

    public const int EXIT_USAGE = 64;

    private const string USAGE = 'usage: moonrise-env exec -- <command> [arguments...]';

    /** @param resource $stderr */
    public function __construct(
        private VariableList $variables,
        private ConfigCache $configCache,
        private ReplacesProcess $process,
        private mixed $stderr = STDERR,
        private ?HttpClientInterface $http = null,
    ) {}

    /**
     * @param  list<string>  $arguments  argv without the program name
     * @param  array<string, string>  $environment
     * @return int an exit code; on success the process has become the command instead
     */
    public function run(array $arguments, array $environment): int
    {
        $command = $this->commandFrom($arguments);

        if ($command === null) {
            $this->say(self::USAGE);

            return self::EXIT_USAGE;
        }

        try {
            $this->process->replaceWith($command, $this->prepare($environment));
        } catch (ConfigLoadFailed|RoleCredentialsMissing|CommandNotStarted $exception) {
            $this->say($exception->getMessage());

            return self::EXIT_FAILED;
        }
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    private function prepare(array $environment): array
    {
        $reference = ConfigReference::fromEnvironment($environment);

        if ($reference === null) {
            return $environment;
        }

        $target = Target::detect($environment);
        $merged = $this->merge($environment, $this->bundle($target, $environment, $reference));

        if ($target === Target::Container) {
            $this->configCache->run($merged);
        }

        return $merged;
    }

    /** @param array<string, string> $environment */
    private function bundle(Target $target, array $environment, ConfigReference $reference): ConfigBundle
    {
        $chunks = SsmConfigSource::forTarget($target, $environment, $this->http)->chunksFor($reference);

        return ConfigBundle::fromChunks($chunks, $reference->sha256);
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    private function merge(array $environment, ConfigBundle $bundle): array
    {
        return (new EnvironmentMerge($this->variables))->merge($environment, $bundle->variables());
    }

    /**
     * @param  list<string>  $arguments
     * @return non-empty-list<string>|null
     */
    private function commandFrom(array $arguments): ?array
    {
        if (count($arguments) < 3 || $arguments[0] !== 'exec' || $arguments[1] !== '--') {
            return null;
        }

        return array_slice($arguments, 2);
    }

    private function say(string $message): void
    {
        fwrite($this->stderr, 'moonrise-env: '.preg_replace('/^Moonrise: /', '', $message).PHP_EOL);
    }
}
