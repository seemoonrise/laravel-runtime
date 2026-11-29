<?php

// Masks one output stream of a command as it arrives (stdout and stderr each get their own): output comes in chunks that can cut a value in two, and a value may span lines or start with another value. So the raw text that could still be the start of a value is held back, before any masking, until more arrives (or the end); the rest, which no value can straddle, is masked and passed on.

namespace Moonrise\Runtime\Lambda;

use Closure;
use Moonrise\Runtime\Logging\OutputMask;

final class StreamMasker
{
    private string $pending = '';

    /** @param Closure(string): void $emit */
    public function __construct(
        private readonly OutputMask $mask,
        private readonly Closure $emit,
    ) {}

    public function append(string $chunk): void
    {
        $raw = $this->pending.$chunk;
        $held = $this->mask->partialMatchAtEnd($raw);

        $this->pending = $held === 0 ? '' : substr($raw, -$held);
        $ready = substr($raw, 0, strlen($raw) - $held);

        if ($ready !== '') {
            ($this->emit)($this->mask->apply($ready));
        }
    }

    public function flush(): void
    {
        if ($this->pending !== '') {
            ($this->emit)($this->mask->apply($this->pending));
            $this->pending = '';
        }
    }
}
