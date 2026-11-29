<?php

// Keeps the last N bytes of a command's output as it streams, and whether anything before them was dropped.

namespace Moonrise\Runtime\Lambda;

final class OutputTail
{
    private string $kept = '';

    private int $seen = 0;

    public function __construct(private readonly int $bytes) {}

    public function append(string $chunk): void
    {
        $this->seen += strlen($chunk);
        $this->kept .= $chunk;

        if (strlen($this->kept) > 2 * $this->bytes) {
            $this->kept = substr($this->kept, -$this->bytes);
        }
    }

    public function text(): string
    {
        return strlen($this->kept) > $this->bytes ? substr($this->kept, -$this->bytes) : $this->kept;
    }

    public function truncated(): bool
    {
        return $this->seen > $this->bytes;
    }
}
