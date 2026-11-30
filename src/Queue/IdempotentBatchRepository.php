<?php

// Laravel's database batch repository, counting each job's failure once. Laravel counts a batch failure (failed() runs before JobFailed) on every delivery that fails, and failures are delivered at least once: a job delivered again after its failure could not be recorded, or after a crash before its message was deleted, or retried by queue:retry-batch and failing again, would count twice and skew the batch's pending and failed counts. Under the batch row's lock, in the same update that reads failed_job_ids, a job already among them changes nothing and is answered as a RepeatedBatchFailure (the counts as they stand); the IdempotentBatch this repository's factory makes then fires no callback for it. Laravel's double count had kept catch and finally from firing twice by accident; the marker keeps them from it on purpose.

namespace Moonrise\Runtime\Queue;

use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Bus\UpdatedBatchJobCounts;
use Illuminate\Database\Connection;

class IdempotentBatchRepository extends DatabaseBatchRepository
{
    /** Only the package's factory: every Batch this repository hands out must know a repeated failure. */
    public function __construct(IdempotentBatchFactory $factory, Connection $connection, string $table)
    {
        parent::__construct($factory, $connection, $table);
    }

    /** @return UpdatedBatchJobCounts a RepeatedBatchFailure when this job's failure was already counted */
    public function incrementFailedJobs(string $batchId, string $jobId)
    {
        $alreadyCounted = false;

        $values = $this->updateAtomicValues($batchId, function ($batch) use ($jobId, &$alreadyCounted) {
            $failedJobIds = array_values((array) json_decode((string) $batch->failed_job_ids, true));
            $alreadyCounted = in_array($jobId, $failedJobIds, true);

            return [
                'pending_jobs' => $batch->pending_jobs,
                'failed_jobs' => $alreadyCounted ? $batch->failed_jobs : $batch->failed_jobs + 1,
                'failed_job_ids' => json_encode($alreadyCounted ? $failedJobIds : [...$failedJobIds, $jobId]),
            ];
        });

        return $alreadyCounted
            ? new RepeatedBatchFailure($values['pending_jobs'], $values['failed_jobs'])
            : new UpdatedBatchJobCounts($values['pending_jobs'], $values['failed_jobs']);
    }
}
