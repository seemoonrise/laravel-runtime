<?php

// The deploy commands a one-off task runs (M3 Task 12), from MOONRISE_DEPLOY_COMMANDS: a JSON list of commands, each
// a non-empty list of argument strings, run without a shell, e.g. [["php","artisan","migrate","--force"]]. The
// control plane tokenises what the owner typed; this side refuses anything else (missing, not JSON, wrong shape).
// On Lambda (the command function, M5-D7) every command must be `php artisan ...`, as the command function's own argv is.

namespace Moonrise\Runtime\Deploy;

use InvalidArgumentException;

final readonly class DeployCommandList
{
    public const string VARIABLE = 'MOONRISE_DEPLOY_COMMANDS';

    /** @param list<non-empty-list<string>> $commands */
    private function __construct(public array $commands) {}

    public static function fromSetting(?string $json, bool $artisanOnly = false): self
    {
        $decoded = json_decode((string) $json, false);

        if (! is_array($decoded) || ! self::allAreCommands($decoded)) {
            throw new InvalidArgumentException('Moonrise: '.self::VARIABLE.' must be a JSON list of commands, each a list of argument strings, such as [["php","artisan","migrate","--force"]].');
        }

        if ($artisanOnly && array_filter($decoded, fn (array $command): bool => ! self::isArtisan($command)) !== []) {
            throw new InvalidArgumentException('Moonrise: on Lambda every deploy command is `php artisan ...`; nothing else runs.');
        }

        return new self($decoded);
    }

    /** `php artisan <command> ...`: a list of strings starting so. */
    public static function isArtisan(mixed $command): bool
    {
        return is_array($command) && array_is_list($command) && count($command) >= 3
            && $command[0] === 'php' && $command[1] === 'artisan'
            && array_filter($command, fn (mixed $argument): bool => ! is_string($argument)) === []
            && $command[2] !== '';
    }

    /** How a command reads in the log: its arguments, quoted where a shell would need it (nothing runs through one). */
    public static function display(array $command): string
    {
        return implode(' ', array_map(
            fn (string $argument) => preg_match('#^[A-Za-z0-9_/.=:@%+,-]+$#', $argument) === 1 ? $argument : escapeshellarg($argument),
            $command,
        ));
    }

    /** @param list<mixed> $commands JSON arrays decode to PHP lists; JSON objects stay objects and are refused */
    private static function allAreCommands(array $commands): bool
    {
        foreach ($commands as $command) {
            if (! self::isCommand($command)) {
                return false;
            }
        }

        return true;
    }

    private static function isCommand(mixed $command): bool
    {
        if (! is_array($command) || $command === []) {
            return false;
        }

        foreach ($command as $argument) {
            if (! is_string($argument)) {
                return false;
            }
        }

        return $command[0] !== '';
    }
}
