<?php

// Unit tests for RoleCredentials: Moonrise's own AWS calls sign with the task or function role, captured before any
// app variable is merged, and never with access keys that happen to be in the environment. HTTP is mocked.

namespace Moonrise\Runtime\Tests\Unit\Aws;

use AsyncAws\Core\Configuration;
use Moonrise\Runtime\Aws\Exceptions\RoleCredentialsMissing;
use Moonrise\Runtime\Aws\RoleCredentials;
use Moonrise\Runtime\Config\Target;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RoleCredentialsTest extends TestCase
{
    #[Test]
    public function a_container_signs_with_the_task_role_and_ignores_access_keys_in_the_environment(): void
    {
        $requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requested) {
            $requested[] = $url;

            return $this->containerCredentials('ASIATASKROLE');
        });

        $provider = RoleCredentials::forTarget(Target::Container, [
            'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' => '/v2/credentials/task-abc',
            'AWS_ACCESS_KEY_ID' => 'AKIAJUNK',
            'AWS_SECRET_ACCESS_KEY' => 'junk',
        ], $http);

        $credentials = $provider->getCredentials($this->clientConfiguration());

        $this->assertSame('ASIATASKROLE', $credentials?->getAccessKeyId());
        $this->assertSame(['http://169.254.170.2/v2/credentials/task-abc'], $requested);
    }

    #[Test]
    public function a_container_can_use_a_full_credentials_uri(): void
    {
        $http = new MockHttpClient(fn (string $method, string $url) => $url === 'http://127.0.0.1:9911/creds'
            ? $this->containerCredentials('ASIAFULLURI')
            : new MockResponse('', ['http_code' => 404]));

        $provider = RoleCredentials::forTarget(Target::Container, ['AWS_CONTAINER_CREDENTIALS_FULL_URI' => 'http://127.0.0.1:9911/creds'], $http);

        $this->assertSame('ASIAFULLURI', $provider->getCredentials($this->clientConfiguration())?->getAccessKeyId());
    }

    #[Test]
    public function a_container_without_a_credentials_endpoint_is_named(): void
    {
        $this->expectException(RoleCredentialsMissing::class);
        $this->expectExceptionMessage('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');

        RoleCredentials::forTarget(Target::Container, ['AWS_ACCESS_KEY_ID' => 'AKIAJUNK']);
    }

    #[Test]
    public function lambda_signs_with_the_role_variables_captured_up_front(): void
    {
        $environment = [
            'AWS_ACCESS_KEY_ID' => 'ASIALAMBDAROLE',
            'AWS_SECRET_ACCESS_KEY' => 'role-secret',
            'AWS_SESSION_TOKEN' => 'role-token',
        ];

        $provider = RoleCredentials::forTarget(Target::Lambda, $environment);
        $environment['AWS_ACCESS_KEY_ID'] = 'AKIALATER';

        $credentials = $provider->getCredentials($this->clientConfiguration());

        $this->assertSame('ASIALAMBDAROLE', $credentials?->getAccessKeyId());
        $this->assertSame('role-token', $credentials?->getSessionToken());
    }

    #[Test]
    public function lambda_without_its_role_variables_is_named(): void
    {
        $this->expectException(RoleCredentialsMissing::class);
        $this->expectExceptionMessage('AWS_SECRET_ACCESS_KEY');

        RoleCredentials::forTarget(Target::Lambda, ['AWS_ACCESS_KEY_ID' => 'ASIALAMBDAROLE']);
    }

    /** What an SDK client would otherwise hand its credential provider: static keys from the environment. */
    private function clientConfiguration(): Configuration
    {
        return Configuration::create(['region' => 'us-east-2', 'accessKeyId' => 'AKIAJUNK', 'accessKeySecret' => 'junk']);
    }

    private function containerCredentials(string $accessKeyId): MockResponse
    {
        return new MockResponse(json_encode([
            'AccessKeyId' => $accessKeyId,
            'SecretAccessKey' => 'secret',
            'Token' => 'token',
            'Expiration' => '2099-01-01T00:00:00Z',
        ]), ['response_headers' => ['content-type' => 'application/json']]);
    }
}
