<?php

// Laravel's Batch, firing nothing for a failure its batch already counted. Its repository (IdempotentBatchRepository) counts each job's failure once and answers a repeat with RepeatedBatchFailure, decided under the batch row's lock; this batch then returns at once (no cancel, progress, failure, catch or finally). A first failure runs Laravel's own recordFailedJob with the counts the repository already answered, so the failure is counted once and Laravel's callback rules are its own, not a copy. Made by IdempotentBatchFactory, so every Batch the package's repository hands out is one (dispatch, Bus::findBatch, a job's batch(), the repository's get and find).

namespace Moonrise\Runtime\Queue;

use Illuminate\Bus\Batch;
use Illuminate\Bus\UpdatedBatchJobCounts;
use Throwable;

final class IdempotentBatch extends Batch
{
    /** @var array{string, UpdatedBatchJobCounts}|null the job id and the counts its failure was recorded with, for Laravel's recordFailedJob */
    private ?array $countedFailure = null;

    /**
     * Records the job's failure once: a repeat changes nothing and fires nothing.
     *
     * @param  Throwable  $e
     */
    public function recordFailedJob(string $jobId, $e)
    {
        $counts = $this->repository->incrementFailedJobs($this->id, $jobId);

        if ($counts instanceof RepeatedBatchFailure) {
            return;
        }

        $this->countedFailure = [$jobId, $counts];

        try {
            parent::recordFailedJob($jobId, $e);
        } finally {
            $this->countedFailure = null;
        }
    }

    /**
     * The counts recordFailedJob already took for this job, handed to Laravel's recordFailedJob in place of a second
     * increment; otherwise Laravel's own.
     *
     * @return UpdatedBatchJobCounts
     */
    public function incrementFailedJobs(string $jobId)
    {
        if ($this->countedFailure !== null && $this->countedFailure[0] === $jobId) {
            $counts = $this->countedFailure[1];
            $this->countedFailure = null;

            return $counts;
        }

        return parent::incrementFailedJobs($jobId);
    }
}
