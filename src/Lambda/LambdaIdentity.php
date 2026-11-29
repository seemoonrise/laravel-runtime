<?php

// Which queue function and invocation this process is, for job lines on Lambda: the function and its version (AWS_LAMBDA_FUNCTION_NAME and AWS_LAMBDA_FUNCTION_VERSION, which Lambda sets) stand where a container's task ARN does, and the request id of the invocation being handled.

namespace Moonrise\Runtime\Lambda;

use Illuminate\Contracts\Config\Repository as Config;
use Moonrise\Runtime\Drain\TaskIdentity;

final class LambdaIdentity implements TaskIdentity
{
    private ?string $requestId = null;

    public function __construct(
        private readonly ?string $function,
        private readonly ?string $version,
    ) {}

    public static function fromConfig(Config $config): self
    {
        $function = $config->get('moonrise.lambda.function_name');
        $version = $config->get('moonrise.lambda.function_version');

        return new self(is_string($function) && $function !== '' ? $function : null, is_scalar($version) && (string) $version !== '' ? (string) $version : null);
    }

    /** "function:version", or the function alone, or null outside Lambda. */
    public function taskArn(): ?string
    {
        if ($this->function === null) {
            return null;
        }

        return $this->version === null ? $this->function : "{$this->function}:{$this->version}";
    }

    public function startInvocation(string $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }
}
