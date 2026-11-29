<?php

// Reads a config version's chunks from SSM in ONE GetParameters call (with decryption; at most 8 names, under the
// API's 10), and returns them in the reference's index order whatever order SSM answers in. The client signs with
// the task or function role captured before the merge (RoleCredentials), in the region the platform set.

namespace Moonrise\Runtime\Config;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Ssm\SsmClient;
use Moonrise\Runtime\Aws\RoleCredentials;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SsmConfigSource
{
    public function __construct(private SsmClient $ssm) {}

    /** @param array<string, string> $environment as it was before the merge */
    public static function forTarget(Target $target, array $environment, ?HttpClientInterface $http = null): self
    {
        $region = $environment['AWS_REGION'] ?? '';

        if ($region === '') {
            throw ConfigLoadFailed::because('AWS_REGION is not set, so the config bundle cannot be read from SSM.');
        }

        $options = array_filter(['region' => $region, 'endpoint' => $environment['AWS_ENDPOINT_URL'] ?? null]);

        return new self(new SsmClient($options, RoleCredentials::forTarget($target, $environment, $http), $http));
    }

    /**
     * @return list<string> the chunk values, in index order
     *
     * @throws ConfigLoadFailed
     */
    public function chunksFor(ConfigReference $reference): array
    {
        $values = $this->fetch($reference->parameterNames);

        return array_map(fn (string $name) => $values[$name] ?? throw $this->missing([$name]), $reference->parameterNames);
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function fetch(array $names): array
    {
        try {
            $result = $this->ssm->getParameters(['Names' => $names, 'WithDecryption' => true]);

            if ($result->getInvalidParameters() !== []) {
                throw $this->missing($result->getInvalidParameters());
            }

            $values = [];

            foreach ($result->getParameters() as $parameter) {
                $values[(string) $parameter->getName()] = (string) $parameter->getValue();
            }

            return $values;
        } catch (AwsException $exception) {
            throw ConfigLoadFailed::because('could not read the config bundle from SSM ('.implode(', ', $names).'): '.$this->describe($exception), $exception);
        }
    }

    /** @param list<string> $names */
    private function missing(array $names): ConfigLoadFailed
    {
        return ConfigLoadFailed::because('SSM has no config chunk '.implode(', ', $names).'.');
    }

    /** The AWS error code and message, which never carry a parameter's value. */
    private function describe(AwsException $exception): string
    {
        if ($exception instanceof HttpException) {
            return trim(($exception->getAwsCode() ?? 'HTTP '.$exception->getCode()).' '.($exception->getAwsMessage() ?? ''));
        }

        return $exception->getMessage();
    }
}
