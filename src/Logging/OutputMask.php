<?php

// Masks environment values in text Moonrise shows (a command's output, a failure's exception): every value of 6 or more characters becomes "[NAME]", longest first so a value inside another is never half revealed. Shorter values are left, being too common to mask without garbling the text. Extracted from ConfigCache, which still masks config:cache's output with it.

namespace Moonrise\Runtime\Logging;

final readonly class OutputMask
{
    public const int MASKED_FROM_LENGTH = 6;

    /** @var array<string, string> name => value, longest value first */
    private array $values;

    /** @param array<string, string> $environment */
    public function __construct(array $environment)
    {
        $values = array_filter($environment, fn (mixed $value): bool => is_string($value) && strlen($value) >= self::MASKED_FROM_LENGTH);
        uasort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $this->values = $values;
    }

    /** This process's own environment. */
    public static function ofThisProcess(): self
    {
        return new self(getenv());
    }

    /**
     * The length of the longest end of $text that is the start of a value but not all of it: what a stream must hold
     * back until more arrives, so a value cut by a chunk or a newline is still masked whole.
     */
    public function partialMatchAtEnd(string $text): int
    {
        $longest = 0;

        foreach ($this->values as $value) {
            for ($length = min(strlen($value) - 1, strlen($text)); $length > $longest; $length--) {
                if (substr($text, -$length) === substr($value, 0, $length)) {
                    $longest = $length;

                    break;
                }
            }
        }

        return $longest;
    }

    public function apply(string $text): string
    {
        foreach ($this->values as $name => $value) {
            $text = str_replace($value, "[{$name}]", $text);
        }

        return $text;
    }
}
