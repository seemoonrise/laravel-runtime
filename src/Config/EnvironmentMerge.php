<?php

// Merges a config bundle into the process environment without overwriting anything (M3-D8, M3-D9). A name the
// shared list marks "always" is refused even when absent, because the platform may set it later (Lambda, an image).
// A name whose list entry fixes its values (REDIS_CLIENT: predis or phpredis, R42-RD-4) is refused with any other value
// only while Moonrise manages what it belongs to (the environment already holds another name of its category, which the
// compiler writes only for a store it manages), naming the variable and what it may be, never the value; otherwise the
// value passes untouched. A name already present is refused too: the save refuses exactly what compile and the modules set, so this only
// trips when something is wrong, and then the start fails instead of running with a value nobody chose.

namespace Moonrise\Runtime\Config;

use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;

final readonly class EnvironmentMerge
{
    public function __construct(private VariableList $variables) {}

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, string>  $bundle
     * @return array<string, string>
     */
    public function merge(array $environment, array $bundle): array
    {
        $this->refuse($this->reservedNames($bundle), 'which Moonrise or the platform sets itself');
        $this->refuseValues($environment, $bundle);
        $this->refuse(array_keys(array_intersect_key($bundle, $environment)), 'which this environment already sets');

        return $environment + $bundle;
    }

    /**
     * @param  array<string, string>  $bundle
     * @return list<string>
     */
    private function reservedNames(array $bundle): array
    {
        return array_values(array_filter(array_keys($bundle), fn (string $name) => $this->variables->isAlways($name)));
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, string>  $bundle
     */
    private function refuseValues(array $environment, array $bundle): void
    {
        foreach ($bundle as $name => $value) {
            if (! $this->variables->permits((string) $name, $value) && $this->variables->environmentHoldsAnotherOfCategoryOf((string) $name, $environment)) {
                throw ConfigLoadFailed::because("the config bundle sets {$name} to a value it may not take: {$name} may only be ".$this->sayOr($this->variables->allowedValuesOf((string) $name) ?? []).'.');
            }
        }
    }

    /** @param list<string> $values */
    private function sayOr(array $values): string
    {
        return count($values) < 2 ? implode('', $values) : implode(', ', array_slice($values, 0, -1)).' or '.$values[array_key_last($values)];
    }

    /** @param list<string> $names */
    private function refuse(array $names, string $why): void
    {
        if ($names === []) {
            return;
        }

        throw ConfigLoadFailed::because('the config bundle sets '.implode(', ', $names).", {$why}.");
    }
}
