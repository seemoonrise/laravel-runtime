<?php

// Test helper: sets process environment variables (putenv) for one test and puts every one back afterwards, for code
// that reads the real environment with getenv(), as the runtime does for its resource bindings.

namespace Moonrise\Runtime\Tests\Support;

trait SetsEnvironment
{
    /** @var array<string, string|false> name => the value before the test changed it */
    private array $savedEnvironment = [];

    protected function setEnvironment(string $name, string|false $value): void
    {
        $this->savedEnvironment[$name] ??= getenv($name);
        putenv($value === false ? $name : "{$name}={$value}");
    }

    /** @param array<string, string> $variables */
    protected function setEnvironmentVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->setEnvironment($name, $value);
        }
    }

    protected function restoreEnvironment(): void
    {
        foreach ($this->savedEnvironment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }

        $this->savedEnvironment = [];
    }
}
