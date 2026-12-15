<?php

// TaskProtection through the ECS agent endpoint every task can reach at $ECS_AGENT_URI:
//   PUT {ECS_AGENT_URI}/task-protection/v1/state  {"ProtectionEnabled": true, "ExpiresInMinutes": 60}
// The agent can answer 200 with a "failure" object, so success means the reply shows the change applied. A protect
// returns the reply's ExpirationDate (capped at the request time plus the lease): the only protection the gate
// may record.

namespace Moonrise\Runtime\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;

final readonly class EcsAgentTaskProtection implements TaskProtection
{
    private const int MIN_LEASE_MINUTES = 1;

    private const int MAX_LEASE_MINUTES = 2880;

    public function __construct(
        private HttpFactory $http,
        private string $agentUri,
    ) {}

    /** The expiry the agent confirmed, never later than the request time plus the lease asked for. */
    public function protect(int $minutes): CarbonImmutable
    {
        $this->assertLeaseLength($minutes);
        $latest = CarbonImmutable::now()->addMinutes($minutes);

        $response = $this->send(['ProtectionEnabled' => true, 'ExpiresInMinutes' => $minutes]);

        return $this->confirmedExpiry($response)?->min($latest) ?? $latest;
    }

    public function release(): void
    {
        $this->send(['ProtectionEnabled' => false]);
    }

    /** @param array{ProtectionEnabled: bool, ExpiresInMinutes?: int} $state */
    private function send(array $state): Response
    {
        try {
            $response = $this->http->acceptJson()->connectTimeout(2)->timeout(5)->put($this->stateUrl(), $state);
        } catch (ConnectionException $exception) {
            throw TaskProtectionFailed::because($exception->getMessage(), $exception);
        }

        $this->assertApplied($response, $state['ProtectionEnabled']);

        return $response;
    }

    private function confirmedExpiry(Response $response): ?CarbonImmutable
    {
        $expiry = $response->json('protection.ExpirationDate');

        return is_string($expiry) && $expiry !== '' ? CarbonImmutable::parse($expiry) : null;
    }

    private function assertApplied(Response $response, bool $wanted): void
    {
        if ($response->json('failure') !== null) {
            throw TaskProtectionFailed::refusedBy((string) $response->json('failure.Reason'));
        }

        if ($response->json('error') !== null) {
            throw TaskProtectionFailed::because($response->json('error.Code').': '.$response->json('error.Message'));
        }

        if ($response->failed()) {
            throw TaskProtectionFailed::because("the agent answered HTTP {$response->status()}");
        }

        if ($response->json('protection.ProtectionEnabled') !== $wanted) {
            throw TaskProtectionFailed::because('the agent replied but did not apply the change');
        }
    }

    private function assertLeaseLength(int $minutes): void
    {
        if ($minutes >= self::MIN_LEASE_MINUTES && $minutes <= self::MAX_LEASE_MINUTES) {
            return;
        }

        throw new InvalidArgumentException(
            'Moonrise: ECS protects a task for '.self::MIN_LEASE_MINUTES.' to '.self::MAX_LEASE_MINUTES." minutes, not {$minutes}."
        );
    }

    private function stateUrl(): string
    {
        return rtrim($this->agentUri, '/').'/task-protection/v1/state';
    }
}
