<?php

// The credentials Moonrise's own AWS calls sign with, pinned to the task or function role and captured from the
// environment as it was before any app variable was merged. An SDK's default chain prefers AWS_ACCESS_KEY_ID over
// the role, so an app's own keys (for S3, say) would otherwise sign Moonrise's SSM reads.
//   container: the ECS credentials endpoint (AWS_CONTAINER_CREDENTIALS_RELATIVE_URI, or _FULL_URI), refreshed on expiry
//   Lambda:    the role variables Lambda sets (AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_SESSION_TOKEN)

namespace Moonrise\Runtime\Aws;

use AsyncAws\Core\Configuration;
use AsyncAws\Core\Credentials\CacheProvider;
use AsyncAws\Core\Credentials\ContainerProvider;
use AsyncAws\Core\Credentials\CredentialProvider;
use AsyncAws\Core\Credentials\Credentials;
use Moonrise\Runtime\Aws\Exceptions\RoleCredentialsMissing;
use Moonrise\Runtime\Config\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class RoleCredentials implements CredentialProvider
{
    private const string RELATIVE_URI = 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI';

    private const string FULL_URI = 'AWS_CONTAINER_CREDENTIALS_FULL_URI';

    private function __construct(
        private ContainerProvider $container,
        private Configuration $pinned,
    ) {}

    /** @param array<string, string> $environment as it was before the merge */
    public static function forTarget(Target $target, array $environment, ?HttpClientInterface $http = null): CredentialProvider
    {
        return match ($target) {
            Target::Container => self::forContainer($environment, $http),
            Target::Lambda => self::forLambda($environment),
        };
    }

    /** @param array<string, string> $environment */
    public static function forContainer(array $environment, ?HttpClientInterface $http = null): CredentialProvider
    {
        $pinned = Configuration::create(self::containerEndpoint($environment));

        return new CacheProvider(new self(new ContainerProvider($http), $pinned));
    }

    /** The client's own configuration is ignored: it falls back to whatever the environment holds now. */
    public function getCredentials(Configuration $configuration): ?Credentials
    {
        return $this->container->getCredentials($this->pinned);
    }

    /** @param array<string, string> $environment */
    private static function forLambda(array $environment): Credentials
    {
        return new Credentials(
            self::required($environment, 'AWS_ACCESS_KEY_ID', 'the function'),
            self::required($environment, 'AWS_SECRET_ACCESS_KEY', 'the function'),
            ($environment['AWS_SESSION_TOKEN'] ?? '') ?: null,
        );
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    private static function containerEndpoint(array $environment): array
    {
        if (($environment[self::RELATIVE_URI] ?? '') !== '') {
            return [Configuration::OPTION_CONTAINER_CREDENTIALS_RELATIVE_URI => $environment[self::RELATIVE_URI]];
        }

        if (($environment[self::FULL_URI] ?? '') !== '') {
            return [Configuration::OPTION_POD_IDENTITY_CREDENTIALS_FULL_URI => $environment[self::FULL_URI]];
        }

        throw RoleCredentialsMissing::variable(self::RELATIVE_URI, 'the task');
    }

    /** @param array<string, string> $environment */
    private static function required(array $environment, string $name, string $where): string
    {
        $value = $environment[$name] ?? '';

        if ($value !== '') {
            return $value;
        }

        throw RoleCredentialsMissing::variable($name, $where);
    }
}
