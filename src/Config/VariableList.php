<?php

// Reads the shared list of environment names (resources/moonrise-variables.json, M3-D9) and says which category a
// name falls in. An entry's name is exact, or a pattern where each "*" matches any run of letters, digits and
// underscores (including none). Matching is case-sensitive, like the environment itself; exact entries win. An entry
// may also list the only values the name may take ("values", R42-RD-1: REDIS_CLIENT is predis or phpredis).

namespace Moonrise\Runtime\Config;

use InvalidArgumentException;

final readonly class VariableList
{
    public const int VERSION = 1;

    private const string NAME_OR_PATTERN = '/^[A-Za-z_*][A-Za-z0-9_*]*$/D';

    public const array ENTRY_FIELDS = ['name', 'category', 'setBy', 'reason', 'values'];

    /**
     * @param  array<string, VariableCategory>  $exact
     * @param  array<string, VariableCategory>  $patterns  regex => category
     * @param  array<string, list<string>>  $exactValues  name => the only values it may take
     * @param  array<string, list<string>>  $patternValues  regex => the only values a name it covers may take
     */
    private function __construct(
        private array $exact,
        private array $patterns,
        private array $exactValues = [],
        private array $patternValues = [],
    ) {}

    public static function shared(): self
    {
        static $shared = null;

        return $shared ??= self::fromJson((string) file_get_contents(self::sharedPath()));
    }

    public static function sharedPath(): string
    {
        return dirname(__DIR__, 2).'/resources/moonrise-variables.json';
    }

    public static function fromJson(string $json): self
    {
        $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        self::assertVersion($document);

        $exact = [];
        $patterns = [];
        $exactValues = [];
        $patternValues = [];

        foreach ($document['variables'] ?? [] as $entry) {
            [$name, $category, $values] = self::parseEntry($entry);
            self::assertNotListedYet($name, $exact, $patterns);

            if (str_contains($name, '*')) {
                $patterns[self::patternToRegex($name)] = $category;
                $values === null || $patternValues[self::patternToRegex($name)] = $values;
            } else {
                $exact[$name] = $category;
                $values === null || $exactValues[$name] = $values;
            }
        }

        return new self($exact, $patterns, $exactValues, $patternValues);
    }

    /** Null when the name is the app's own. */
    public function categoryOf(string $name): ?VariableCategory
    {
        if (isset($this->exact[$name])) {
            return $this->exact[$name];
        }

        foreach ($this->patterns as $regex => $category) {
            if (preg_match($regex, $name) === 1) {
                return $category;
            }
        }

        return null;
    }

    /**
     * The only values the name may take, or null when any value is the app's to choose.
     *
     * @return list<string>|null
     */
    public function allowedValuesOf(string $name): ?array
    {
        if (isset($this->exact[$name])) {
            return $this->exactValues[$name] ?? null;
        }

        foreach ($this->patterns as $regex => $category) {
            if (preg_match($regex, $name) === 1) {
                return $this->patternValues[$regex] ?? null;
            }
        }

        return null;
    }

    /** Whether the value is one the list lets the name take: any value, for a name with no fixed set. */
    public function permits(string $name, string $value): bool
    {
        $allowed = $this->allowedValuesOf($name);

        return $allowed === null || in_array($value, $allowed, true);
    }

    /**
     * Whether the process environment (never a bundle) already holds another name of this name's category. For a
     * managed-* name that says Moonrise manages the store: the compiler writes the category's other names only then
     * (REDIS_URL for the cache), so no new variable is needed to tell. False for a name the app owns.
     *
     * @param  array<string, string>  $environment
     */
    public function environmentHoldsAnotherOfCategoryOf(string $name, array $environment): bool
    {
        $category = $this->categoryOf($name);

        if ($category === null) {
            return false;
        }

        foreach (array_keys($environment) as $held) {
            if ((string) $held !== $name && $this->categoryOf((string) $held) === $category) {
                return true;
            }
        }

        return false;
    }

    public function isAlways(string $name): bool
    {
        return $this->categoryOf($name) === VariableCategory::Always;
    }

    private static function assertVersion(mixed $document): void
    {
        if (is_array($document) && ($document['version'] ?? null) === self::VERSION) {
            return;
        }

        throw new InvalidArgumentException('Moonrise: the variable list must be version '.self::VERSION.'.');
    }

    /** @return array{0: string, 1: VariableCategory, 2: list<string>|null} */
    private static function parseEntry(mixed $entry): array
    {
        if (! is_array($entry)) {
            throw new InvalidArgumentException('Moonrise: every variable list entry must be an object.');
        }

        $unknown = array_diff(array_keys($entry), self::ENTRY_FIELDS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Moonrise: unknown variable list field(s): '.implode(', ', $unknown).'.');
        }

        return [
            self::parseName($entry['name'] ?? null),
            self::parseCategory($entry['category'] ?? null),
            array_key_exists('values', $entry) ? self::parseValues($entry['values']) : null,
        ];
    }

    /** @return list<string> */
    private static function parseValues(mixed $values): array
    {
        $listed = is_array($values) && array_is_list($values) && $values !== [];

        if ($listed && count(array_filter($values, fn (mixed $value) => is_string($value) && $value !== '')) === count($values) && count(array_unique($values)) === count($values)) {
            return $values;
        }

        throw new InvalidArgumentException('Moonrise: a variable list entry\'s values must be a list of distinct, non-empty texts.');
    }

    private static function parseName(mixed $name): string
    {
        if (is_string($name) && preg_match(self::NAME_OR_PATTERN, $name) === 1) {
            return $name;
        }

        throw new InvalidArgumentException('Moonrise: a variable list name must be an environment name or a pattern with "*".');
    }

    private static function parseCategory(mixed $category): VariableCategory
    {
        $parsed = is_string($category) ? VariableCategory::tryFrom($category) : null;

        if ($parsed !== null) {
            return $parsed;
        }

        throw new InvalidArgumentException('Moonrise: unknown variable category ['.json_encode($category).'].');
    }

    /**
     * @param  array<string, VariableCategory>  $exact
     * @param  array<string, VariableCategory>  $patterns
     */
    private static function assertNotListedYet(string $name, array $exact, array $patterns): void
    {
        if (! isset($exact[$name]) && ! isset($patterns[self::patternToRegex($name)])) {
            return;
        }

        throw new InvalidArgumentException("Moonrise: {$name} is listed twice in the variable list.");
    }

    private static function patternToRegex(string $pattern): string
    {
        $parts = array_map(fn (string $part) => preg_quote($part, '/'), explode('*', $pattern));

        return '/^'.implode('[A-Za-z0-9_]*', $parts).'$/D';
    }
}
