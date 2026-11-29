<?php

// What happened to one failed job a person named: retried (and where to), forgotten, not found, or refused (and why).

namespace Moonrise\Runtime\Queue;

final readonly class FailedJobOutcome
{
    private function __construct(
        public string $uuid,
        public string $status,
        public ?string $placement = null,
        public ?string $reason = null,
    ) {}

    public static function retried(string $uuid, Placement $placement): self
    {
        return new self($uuid, 'retried', FailedJobRetry::describe($placement));
    }

    public static function forgotten(string $uuid): self
    {
        return new self($uuid, 'forgotten');
    }

    public static function notFound(string $uuid): self
    {
        return new self($uuid, 'not-found', reason: "No failed job has uuid [{$uuid}].");
    }

    public static function refused(string $uuid, string $reason): self
    {
        return new self($uuid, 'refused', reason: $reason);
    }

    public function succeeded(): bool
    {
        return in_array($this->status, ['retried', 'forgotten'], true);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter(['uuid' => $this->uuid, 'status' => $this->status, 'placement' => $this->placement, 'reason' => $this->reason], fn (?string $value): bool => $value !== null);
    }
}
