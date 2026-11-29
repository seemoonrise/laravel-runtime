<?php

// Unit tests for SsmConfigSource: every chunk of a config version comes from ONE GetParameters call (with
// decryption), in the reference's index order. Anything missing fails closed. SSM is Symfony's mock HTTP client.

namespace Moonrise\Runtime\Tests\Unit\Config;

use AsyncAws\Ssm\SsmClient;
use Moonrise\Runtime\Config\ConfigReference;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Moonrise\Runtime\Config\SsmConfigSource;
use Moonrise\Runtime\Config\Target;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SsmConfigSourceTest extends TestCase
{
    private const string CANARY = 'canary-0d9e8f7a6b5c';

    private const array NAMES = ['/moonrise/a1b2c3/config/v3/0', '/moonrise/a1b2c3/config/v3/1', '/moonrise/a1b2c3/config/v3/2'];

    #[Test]
    public function it_reads_every_chunk_in_one_decrypted_request_and_keeps_index_order(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = ['target' => $this->header($options, 'x-amz-target'), 'body' => json_decode($options['body'], true)];

            return $this->parameters(['/moonrise/a1b2c3/config/v3/2' => 'c', '/moonrise/a1b2c3/config/v3/0' => 'a', '/moonrise/a1b2c3/config/v3/1' => 'b']);
        });

        $chunks = $this->source($http)->chunksFor($this->reference());

        $this->assertSame(['a', 'b', 'c'], $chunks);
        $this->assertSame([['target' => 'AmazonSSM.GetParameters', 'body' => ['Names' => self::NAMES, 'WithDecryption' => true]]], $requests);
    }

    #[Test]
    public function a_parameter_ssm_reports_invalid_fails_and_is_named(): void
    {
        $http = new MockHttpClient($this->parameters(
            ['/moonrise/a1b2c3/config/v3/0' => self::CANARY, '/moonrise/a1b2c3/config/v3/1' => 'b'],
            invalid: ['/moonrise/a1b2c3/config/v3/2'],
        ));

        try {
            $this->source($http)->chunksFor($this->reference());
            $this->fail('Expected the invalid parameter to fail the load.');
        } catch (ConfigLoadFailed $exception) {
            $this->assertStringContainsString('/moonrise/a1b2c3/config/v3/2', $exception->getMessage());
            $this->assertStringNotContainsString(self::CANARY, $exception->getMessage());
        }
    }

    #[Test]
    public function a_parameter_missing_from_the_reply_fails_and_is_named(): void
    {
        $http = new MockHttpClient($this->parameters(['/moonrise/a1b2c3/config/v3/0' => 'a', '/moonrise/a1b2c3/config/v3/2' => 'c']));

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('/moonrise/a1b2c3/config/v3/1');

        $this->source($http)->chunksFor($this->reference());
    }

    #[Test]
    public function an_aws_error_fails(): void
    {
        $http = new MockHttpClient($this->awsJson(['__type' => 'AccessDeniedException', 'message' => 'not authorized'], 400));

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('AccessDeniedException');

        $this->source($http)->chunksFor($this->reference());
    }

    #[Test]
    public function a_network_failure_fails(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host: ssm.us-east-2.amazonaws.com']));

        $this->expectException(ConfigLoadFailed::class);

        $this->source($http)->chunksFor($this->reference());
    }

    #[Test]
    public function the_region_is_required(): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('AWS_REGION');

        SsmConfigSource::forTarget(Target::Lambda, ['AWS_ACCESS_KEY_ID' => 'ASIA', 'AWS_SECRET_ACCESS_KEY' => 'x']);
    }

    private function source(MockHttpClient $http): SsmConfigSource
    {
        return new SsmConfigSource(new SsmClient(
            ['region' => 'us-east-2', 'accessKeyId' => 'test', 'accessKeySecret' => 'test'],
            httpClient: $http,
        ));
    }

    private function reference(): ConfigReference
    {
        return ConfigReference::fromEnvironment([
            'MOONRISE_CONFIG_PARAMETERS' => implode(',', self::NAMES),
            'MOONRISE_CONFIG_SHA256' => str_repeat('a', 64),
        ]);
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<string>  $invalid
     */
    private function parameters(array $values, array $invalid = []): MockResponse
    {
        $parameters = [];

        foreach ($values as $name => $value) {
            $parameters[] = ['Name' => $name, 'Type' => 'SecureString', 'Value' => $value, 'Version' => 1];
        }

        return $this->awsJson(['Parameters' => $parameters, 'InvalidParameters' => $invalid]);
    }

    /** @param array<string, mixed> $body */
    private function awsJson(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/x-amz-json-1.1'],
        ]);
    }

    /** @param array{headers?: list<string>} $options */
    private function header(array $options, string $name): ?string
    {
        foreach ($options['headers'] ?? [] as $line) {
            [$key, $value] = array_map('trim', explode(':', $line, 2));

            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }
}
