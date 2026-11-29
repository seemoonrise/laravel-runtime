<?php

// One config version's variables (M3-D7), in the canonical form the control plane stores and moonrise-env reads:
// a JSON object, keys in byte order, PHP's json_encode with JSON_UNESCAPED_SLASHES (pure ASCII, so bytes equal
// characters), cut into SSM chunks of 4,096 bytes. tests/fixtures/config-bundle-vectors.json pins the format.
// Reassembly fails closed: wrong hash, non-canonical text, a bad name or value. Errors never print a value.

namespace Moonrise\Runtime\Config;

use JsonException;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;

final readonly class ConfigBundle
{
    public const int CHUNK_BYTES = 4096;

    public const int MAX_CHUNKS = 8;

    private const string NAME = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    private const string BREF_REFERENCE_PREFIX = 'bref-ssm:';

    private const int ENCODING = JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR;

    /** @param array<string, string> $variables */
    private function __construct(private array $variables) {}

    /** @param array<string, string> $variables */
    public static function canonicalJson(array $variables): string
    {
        self::assertValidVariables($variables);
        ksort($variables, SORT_STRING);

        return json_encode($variables, self::ENCODING);
    }

    /**
     * @param  list<string>  $chunks  in parameter index order
     *
     * @throws ConfigLoadFailed
     */
    public static function fromChunks(array $chunks, string $sha256): self
    {
        $canonical = implode('', $chunks);

        if (! hash_equals($sha256, hash('sha256', $canonical))) {
            throw ConfigLoadFailed::because('the config bundle read from SSM does not match MOONRISE_CONFIG_SHA256.');
        }

        $variables = self::decode($canonical);

        if (self::canonicalJson($variables) !== $canonical) {
            throw ConfigLoadFailed::because('the config bundle is not in canonical form.');
        }

        return new self($variables);
    }

    /** @return array<string, string> */
    public function variables(): array
    {
        return $this->variables;
    }

    /** @return array<string, string> */
    private static function decode(string $canonical): array
    {
        try {
            $decoded = json_decode($canonical, true, depth: 2, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ConfigLoadFailed::because('the config bundle is not a flat JSON object of strings.');
        }

        if (! is_array($decoded)) {
            throw ConfigLoadFailed::because('the config bundle is not a JSON object.');
        }

        return $decoded;
    }

    /** @param array<mixed, mixed> $variables */
    private static function assertValidVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            self::assertValidName((string) $name);
            self::assertValidValue((string) $name, $value);
        }
    }

    private static function assertValidName(string $name): void
    {
        if (preg_match(self::NAME, $name) === 1) {
            return;
        }

        throw ConfigLoadFailed::because('the config bundle has '.self::shown($name).', which is not an environment variable name.');
    }

    private static function assertValidValue(string $name, mixed $value): void
    {
        $problem = match (true) {
            ! is_string($value) => 'is not a string',
            ! mb_check_encoding($value, 'UTF-8') => 'is not valid UTF-8',
            str_contains($value, "\0") => 'holds a NUL byte',
            str_starts_with($value, self::BREF_REFERENCE_PREFIX) => 'starts with bref-ssm:, which Bref would resolve as a reference',
            default => null,
        };

        if ($problem !== null) {
            throw ConfigLoadFailed::because("the config bundle's value for {$name} {$problem}.");
        }
    }

    private static function shown(string $name): string
    {
        return (string) json_encode($name, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
