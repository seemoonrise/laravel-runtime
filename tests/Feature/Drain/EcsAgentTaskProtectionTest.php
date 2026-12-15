<?php

// Feature tests for EcsAgentTaskProtection: the ECS agent endpoint inside a task that turns scale-in
// protection on and off. Shapes follow the AWS docs (task-scale-in-protection-endpoint, read 2026-10-22).

namespace Moonrise\Runtime\Tests\Feature\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Moonrise\Runtime\Drain\EcsAgentTaskProtection;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Drain\ProtectionRefusal;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class EcsAgentTaskProtectionTest extends TestCase
{
    private const string AGENT_URI = 'http://169.254.170.2/api/task-abc';

    private const string STATE_URL = self::AGENT_URI.'/task-protection/v1/state';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function protecting_puts_the_lease_length_to_the_agent(): void
    {
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: true))]);

        $this->client()->protect(60);

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === self::STATE_URL
            && $request->data() === ['ProtectionEnabled' => true, 'ExpiresInMinutes' => 60]);
    }

    #[Test]
    public function protecting_returns_the_expiry_the_agent_confirmed(): void
    {
        CarbonImmutable::setTestNow('2026-10-22 06:00:00');
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: true, expires: '2026-10-22T06:59:30Z'))]);

        $until = $this->client()->protect(60);

        $this->assertSame('2026-10-22T06:59:30+00:00', $until->toIso8601String());
    }

    #[Test]
    public function a_confirmed_expiry_is_never_taken_beyond_what_was_asked(): void
    {
        CarbonImmutable::setTestNow('2026-10-22 06:00:00');
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: true, expires: '2026-10-22T09:00:00Z'))]);

        $this->assertSame('2026-10-22T07:00:00+00:00', $this->client()->protect(60)->toIso8601String());
    }

    #[Test]
    public function without_an_expiry_in_the_reply_the_request_time_plus_the_lease_counts(): void
    {
        CarbonImmutable::setTestNow('2026-10-22 06:00:00');
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: true, expires: null))]);

        $this->assertSame('2026-10-22T07:00:00+00:00', $this->client()->protect(60)->toIso8601String());
    }

    #[Test]
    public function releasing_turns_protection_off(): void
    {
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: false))]);

        $this->client()->release();

        Http::assertSent(fn (Request $request) => $request->data() === ['ProtectionEnabled' => false]);
    }

    #[Test]
    public function a_failure_object_is_an_error_even_on_a_200(): void
    {
        Http::fake([self::STATE_URL => Http::response([
            'failure' => ['Arn' => 'arn:aws:ecs:us-east-2:424242424242:task/x', 'Detail' => null, 'Reason' => 'TASK_NOT_VALID'],
        ])]);

        $this->expectException(TaskProtectionFailed::class);
        $this->expectExceptionMessage('TASK_NOT_VALID');

        $this->client()->protect(60);
    }

    #[Test]
    public function a_deployment_blocked_failure_is_a_scale_in_refusal(): void
    {
        Http::fake([self::STATE_URL => Http::response([
            'failure' => ['Arn' => 'arn:aws:ecs:us-east-2:424242424242:task/x', 'Detail' => null, 'Reason' => 'DEPLOYMENT_BLOCKED'],
        ])]);

        try {
            $this->client()->protect(60);
            $this->fail('A refusal must be thrown.');
        } catch (TaskProtectionFailed $exception) {
            $this->assertSame(ProtectionRefusal::DeploymentBlocked, $exception->refusal);
            $this->assertStringContainsString('DEPLOYMENT_BLOCKED', $exception->getMessage());
        }
    }

    #[Test]
    public function a_failure_with_any_other_reason_is_not_a_scale_in_refusal(): void
    {
        Http::fake([self::STATE_URL => Http::response([
            'failure' => ['Arn' => 'arn:aws:ecs:us-east-2:424242424242:task/x', 'Detail' => null, 'Reason' => 'TASK_NOT_VALID'],
        ])]);

        try {
            $this->client()->protect(60);
            $this->fail('A failure must be thrown.');
        } catch (TaskProtectionFailed $exception) {
            $this->assertNull($exception->refusal);
        }
    }

    #[Test]
    #[TestWith(['error object', ['error' => ['Code' => 'DEPLOYMENT_BLOCKED', 'Message' => 'x']], 400])]
    #[TestWith(['bare HTTP error', [], 500])]
    public function errors_that_are_not_a_failure_reason_are_never_a_scale_in_refusal(string $why, array $body, int $status): void
    {
        Http::fake([self::STATE_URL => Http::response($body, $status)]);

        try {
            $this->client()->protect(60);
            $this->fail("{$why} must be thrown.");
        } catch (TaskProtectionFailed $exception) {
            $this->assertNull($exception->refusal);
        }
    }

    #[Test]
    public function an_unreachable_agent_is_never_a_scale_in_refusal(): void
    {
        Http::fake(fn () => throw new ConnectionException('DEPLOYMENT_BLOCKED'));

        try {
            $this->client()->protect(60);
            $this->fail('A connection error must be thrown.');
        } catch (TaskProtectionFailed $exception) {
            $this->assertNull($exception->refusal);
        }
    }

    #[Test]
    public function an_error_object_is_an_error(): void
    {
        Http::fake([self::STATE_URL => Http::response([
            'requestID' => 'req-1',
            'error' => ['Arn' => 'arn:aws:ecs:us-east-2:424242424242:task/x', 'Code' => 'ThrottlingException', 'Message' => 'Rate exceeded'],
        ], 400)]);

        $this->expectException(TaskProtectionFailed::class);
        $this->expectExceptionMessage('ThrottlingException');

        $this->client()->protect(60);
    }

    #[Test]
    public function a_reply_that_did_not_apply_the_change_is_an_error(): void
    {
        Http::fake([self::STATE_URL => Http::response($this->protection(enabled: false))]);

        $this->expectException(TaskProtectionFailed::class);
        $this->expectExceptionMessage('did not apply');

        $this->client()->protect(60);
    }

    #[Test]
    public function an_unreachable_agent_is_an_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->expectException(TaskProtectionFailed::class);
        $this->expectExceptionMessage('Connection refused');

        $this->client()->protect(60);
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([2881])]
    public function a_lease_outside_what_ecs_allows_is_refused_before_calling(int $minutes): void
    {
        Http::fake();

        try {
            $this->client()->protect($minutes);
            $this->fail('Expected the lease length to be refused.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    private function client(): EcsAgentTaskProtection
    {
        return new EcsAgentTaskProtection(Http::getFacadeRoot(), self::AGENT_URI);
    }

    /** @return array{protection: array{ExpirationDate: ?string, ProtectionEnabled: bool, TaskArn: string}} */
    private function protection(bool $enabled, ?string $expires = '2026-10-22T07:00:00Z'): array
    {
        return ['protection' => [
            'ExpirationDate' => $enabled ? $expires : null,
            'ProtectionEnabled' => $enabled,
            'TaskArn' => 'arn:aws:ecs:us-east-2:424242424242:task/x',
        ]];
    }
}
