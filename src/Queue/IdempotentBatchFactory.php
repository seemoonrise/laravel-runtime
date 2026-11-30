<?php

// Laravel's batch factory, making IdempotentBatch in place of Batch, with the same arguments. IdempotentBatchRepository takes only this factory, so no Batch it hands out can miss the rule that a repeated failure fires nothing.

namespace Moonrise\Runtime\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Bus\BatchFactory;
use Illuminate\Bus\BatchRepository;

final class IdempotentBatchFactory extends BatchFactory
{
    /**
     * @param  array<int, string>  $failedJobIds
     * @param  array<string, mixed>  $options
     * @return IdempotentBatch
     */
    public function make(BatchRepository $repository,
        string $id,
        string $name,
        int $totalJobs,
        int $pendingJobs,
        int $failedJobs,
        array $failedJobIds,
        array $options,
        CarbonImmutable $createdAt,
        ?CarbonImmutable $cancelledAt,
        ?CarbonImmutable $finishedAt)
    {
        return new IdempotentBatch($this->queue, $repository, $id, $name, $totalJobs, $pendingJobs, $failedJobs, $failedJobIds, $options, $createdAt, $cancelledAt, $finishedAt);
    }
}
