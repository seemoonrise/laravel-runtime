<?php

// TaskIdentity from the ECS task metadata endpoint v4 every task container can reach:
//   GET ${ECS_CONTAINER_METADATA_URI_V4}/task  ->  {"TaskARN": "arn:aws:ecs:...:task/<cluster>/<id>", ...}
// Asked once and remembered. A failure leaves the ARN unknown and is retried after a minute, so a slow endpoint
// never delays every job.

namespace Moonrise\Runtime\Drain;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Throwable;

final class TaskMetadata implements TaskIdentity
{
    private const int RETRY_AFTER_SECONDS = 60;

    private ?string $arn = null;

    private ?CarbonImmutable $lastFailure = null;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly ?string $metadataUri,
    ) {}

    public function taskArn(): ?string
    {
        if ($this->arn !== null || ! $this->mayAsk()) {
            return $this->arn;
        }

        try {
            $this->arn = $this->ask();
        } catch (Throwable) {
            $this->lastFailure = CarbonImmutable::now();
        }

        return $this->arn;
    }

    private function mayAsk(): bool
    {
        if ($this->metadataUri === null || $this->metadataUri === '') {
            return false;
        }

        return $this->lastFailure === null || CarbonImmutable::now()->greaterThan($this->lastFailure->addSeconds(self::RETRY_AFTER_SECONDS));
    }

    private function ask(): ?string
    {
        $arn = $this->http->connectTimeout(1)->timeout(2)->get(rtrim((string) $this->metadataUri, '/').'/task')->throw()->json('TaskARN');

        return is_string($arn) && $arn !== '' ? $arn : throw new \UnexpectedValueException('no TaskARN in the task metadata');
    }
}
