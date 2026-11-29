<?php

// The edge secrets this process accepts: M4-D10's accepted slots, which the compiler writes as MOONRISE_EDGE_SECRET and MOONRISE_EDGE_SECRET_PREVIOUS (one or two; slot a keeps today's SSM parameter, so an M2 or M3 environment's single secret is simply slot a). Held only as SHA-256 digests, so the object never contains a secret a log line or a dump could print, and compared in constant time: every slot is checked, as fixed-length digests, whatever the presented value's length. A value still in its bref-ssm: form was never resolved, so it counts as no secret at all, and its guessable text never opens the app.

namespace Moonrise\Runtime\Http;

use Illuminate\Contracts\Config\Repository as Config;
use SensitiveParameter;

final readonly class EdgeSecrets
{
    private const string UNRESOLVED_REFERENCE = 'bref-ssm:';

    /** @var list<string> */
    private const array SLOTS = ['moonrise.edge.secret', 'moonrise.edge.previous_secret'];

    /** @param list<string> $digests */
    private function __construct(private array $digests) {}

    public static function fromConfig(Config $config): self
    {
        $digests = [];

        foreach (self::SLOTS as $slot) {
            $digest = self::digestOf($config->get($slot));

            if ($digest !== null) {
                $digests[] = $digest;
            }
        }

        return new self($digests);
    }

    public function isConfigured(): bool
    {
        return $this->digests !== [];
    }

    public function accepts(#[SensitiveParameter] string $presented): bool
    {
        $presentedDigest = hash('sha256', $presented, true);
        $accepted = false;

        foreach ($this->digests as $digest) {
            $matches = hash_equals($digest, $presentedDigest);
            $accepted = $accepted || $matches;
        }

        return $accepted;
    }

    private static function digestOf(#[SensitiveParameter] mixed $secret): ?string
    {
        if (! is_string($secret) || $secret === '' || str_starts_with($secret, self::UNRESOLVED_REFERENCE)) {
            return null;
        }

        return hash('sha256', $secret, true);
    }
}
