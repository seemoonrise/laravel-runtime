<?php

// ReleaseSource backed by an SSM parameter (for example /moonrise/m0/live-release) holding the live release number.
// Moonrise's deploy writes it once the new release is serving, and every worker task reads it on each drain tick.

namespace Moonrise\Runtime\Drain;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Ssm\SsmClient;
use Moonrise\Runtime\Drain\Exceptions\LiveReleaseUnknown;

final readonly class SsmReleaseSource implements ReleaseSource
{
    public function __construct(
        private SsmClient $ssm,
        private string $parameterName,
    ) {}

    public function liveRelease(): int
    {
        $value = trim((string) $this->readParameter());

        if (! ctype_digit($value) || (int) $value < 1) {
            throw new LiveReleaseUnknown("Moonrise: SSM parameter [{$this->parameterName}] holds [{$value}], not a release number.");
        }

        return (int) $value;
    }

    private function readParameter(): ?string
    {
        try {
            return $this->ssm->getParameter(['Name' => $this->parameterName])->getParameter()?->getValue();
        } catch (AwsException $exception) {
            throw new LiveReleaseUnknown(
                "Moonrise: could not read SSM parameter [{$this->parameterName}]: {$exception->getMessage()}",
                previous: $exception,
            );
        }
    }
}
