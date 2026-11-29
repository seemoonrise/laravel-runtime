<?php

// Laravel's database batch repository, counting each job's failure once. Laravel counts a batch failure (failed() runs before JobFailed) on every delivery that fails, and failures are delivered at least once: a job delivered again after its failure could not be recorded, or after a crash before its message was deleted, would count twice and skew the batch's pending and failed counts. Under the batch row's lock, a job already among failed_job_ids changes nothing; the counts are answered as they stand.

namespace Moonrise\Runtime\Queue;

use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Bus\UpdatedBatchJobCounts;

class IdempotentBatchRepository extends DatabaseBatchRepository
{
    public function incrementFailedJobs(string $batchId, string $jobId)
    {
        $values = $this->updateAtomicValues($batchId, function ($batch) use ($jobId) {
            $failedJobIds = (array) json_decode((string) $batch->failed_job_ids, true);
            $alreadyCounted = in_array($jobId, $failedJobIds, true);

            return [
                'pending_jobs' => $batch->pending_jobs,
                'failed_jobs' => $alreadyCounted ? $batch->failed_jobs : $batch->failed_jobs + 1,
                'failed_job_ids' => json_encode($alreadyCounted ? array_values($failedJobIds) : [...array_values($failedJobIds), $jobId]),
            ];
        });

        return new UpdatedBatchJobCounts($values['pending_jobs'], $values['failed_jobs']);
    }
}
