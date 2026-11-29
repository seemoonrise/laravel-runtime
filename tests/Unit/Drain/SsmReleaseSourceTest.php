<?php

// Unit tests for SsmReleaseSource: the live release number lives in an SSM parameter the deploy writes once traffic
// has moved. Releases are increasing integers, so a task can tell "newer than mine" from "not live yet". Every failure must surface as LiveReleaseUnknown, which the coordinator treats as "keep serving".
// The HTTP client is Symfony's mock, so nothing here can reach real AWS.

namespace Moonrise\Runtime\Tests\Unit\Drain;

use AsyncAws\Ssm\SsmClient;
use Moonrise\Runtime\Drain\Exceptions\LiveReleaseUnknown;
use Moonrise\Runtime\Drain\SsmReleaseSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SsmReleaseSourceTest extends TestCase
{
    private const string PARAMETER = '/moonrise/m0/live-release';

    #[Test]
    public function it_reads_the_live_release_from_the_parameter(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('AmazonSSM.GetParameter', $this->header($options, 'x-amz-target'));
            $this->assertSame(['Name' => self::PARAMETER], json_decode($options['body'], true));

            return $this->awsJson(['Parameter' => ['Name' => self::PARAMETER, 'Type' => 'String', 'Value' => '43', 'Version' => 7]]);
        });

        $this->assertSame(43, $this->source($http)->liveRelease());
    }

    #[Test]
    public function a_missing_parameter_means_the_live_release_is_unknown(): void
    {
        $http = new MockHttpClient($this->awsJson(['__type' => 'ParameterNotFound', 'message' => 'not found'], 400));

        $this->expectException(LiveReleaseUnknown::class);
        $this->expectExceptionMessage(self::PARAMETER);

        $this->source($http)->liveRelease();
    }

    #[Test]
    public function a_network_failure_means_the_live_release_is_unknown(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host: ssm.us-east-2.amazonaws.com']));

        $this->expectException(LiveReleaseUnknown::class);

        $this->source($http)->liveRelease();
    }

    #[Test]
    public function a_blank_value_means_the_live_release_is_unknown(): void
    {
        $http = new MockHttpClient($this->awsJson(['Parameter' => ['Name' => self::PARAMETER, 'Type' => 'String', 'Value' => ' ']]));

        $this->expectException(LiveReleaseUnknown::class);

        $this->source($http)->liveRelease();
    }

    #[Test]
    public function a_value_that_is_not_a_release_number_means_the_live_release_is_unknown(): void
    {
        $http = new MockHttpClient($this->awsJson(['Parameter' => ['Name' => self::PARAMETER, 'Type' => 'String', 'Value' => '43-hotfix']]));

        $this->expectException(LiveReleaseUnknown::class);
        $this->expectExceptionMessage('43-hotfix');

        $this->source($http)->liveRelease();
    }

    private function source(MockHttpClient $http): SsmReleaseSource
    {
        $ssm = new SsmClient(
            ['region' => 'us-east-2', 'accessKeyId' => 'test', 'accessKeySecret' => 'test'],
            httpClient: $http,
        );

        return new SsmReleaseSource($ssm, self::PARAMETER);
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
