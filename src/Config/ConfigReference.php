<?php

// Which config version this process loads (M3-D8), read from the environment the task definition or function set:
//   MOONRISE_CONFIG_PARAMETERS  /moonrise/{namespace}/config/v{N}/0,/moonrise/{namespace}/config/v{N}/1,...
//   MOONRISE_CONFIG_SHA256      the lowercase hex SHA-256 of the canonical bundle
// Neither set means there is nothing to load. Anything else malformed fails closed.

namespace Moonrise\Runtime\Config;

use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;

final readonly class ConfigReference
{
    public const string PARAMETERS = 'MOONRISE_CONFIG_PARAMETERS';

    public const string SHA256 = 'MOONRISE_CONFIG_SHA256';

    private const string CHUNK_NAME = '#^(/moonrise/[a-z][a-z0-9]{5}/config/v[1-9][0-9]*/)(0|[1-9][0-9]*)$#D';

    private const string HASH = '/^[0-9a-f]{64}$/D';

    /** @param list<string> $parameterNames */
    private function __construct(
        public array $parameterNames,
        public string $sha256,
    ) {}

    /** @param array<string, string> $environment */
    public static function fromEnvironment(array $environment): ?self
    {
        $parameters = $environment[self::PARAMETERS] ?? '';
        $sha256 = $environment[self::SHA256] ?? '';

        if ($parameters === '' && $sha256 === '') {
            return null;
        }

        self::assertBothSet($parameters, $sha256);

        return new self(self::parseNames($parameters), self::parseHash($sha256));
    }

    private static function assertBothSet(string $parameters, string $sha256): void
    {
        $missing = match (true) {
            $parameters === '' => self::PARAMETERS,
            $sha256 === '' => self::SHA256,
            default => null,
        };

        if ($missing !== null) {
            throw ConfigLoadFailed::because("{$missing} is not set, but the rest of the config reference is.");
        }
    }

    /** @return list<string> */
    private static function parseNames(string $parameters): array
    {
        $names = explode(',', $parameters);

        if (count($names) > ConfigBundle::MAX_CHUNKS) {
            throw self::malformed('it lists more than '.ConfigBundle::MAX_CHUNKS.' chunks');
        }

        $prefix = null;

        foreach ($names as $index => $name) {
            $prefix ??= self::prefixOf($name);
            self::assertChunk($name, $prefix, $index);
        }

        return $names;
    }

    private static function assertChunk(string $name, string $prefix, int $index): void
    {
        if ($name === $prefix.$index) {
            return;
        }

        throw self::malformed('its chunks must be one version\'s /0, /1, ... in order');
    }

    private static function prefixOf(string $name): string
    {
        if (preg_match(self::CHUNK_NAME, $name, $matches) === 1) {
            return $matches[1];
        }

        throw self::malformed('a chunk is not /moonrise/{namespace}/config/v{version}/{index}');
    }

    private static function parseHash(string $sha256): string
    {
        if (preg_match(self::HASH, $sha256) === 1) {
            return $sha256;
        }

        throw ConfigLoadFailed::because(self::SHA256.' must be 64 lowercase hex digits.');
    }

    private static function malformed(string $why): ConfigLoadFailed
    {
        return ConfigLoadFailed::because(self::PARAMETERS." is malformed: {$why}.");
    }
}
