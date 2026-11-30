<?php

// The batch repository's answer to a failure of a job its batch had already counted (a redelivered failure, or a retried job that failed again): the counts as they stand, unchanged, marked as a repeat. The decision is taken under the batch row's lock, in the same update that read failed_job_ids, so two deliveries racing get one first failure and one repeat. IdempotentBatch fires nothing on it.

namespace Moonrise\Runtime\Queue;

use Illuminate\Bus\UpdatedBatchJobCounts;

final class RepeatedBatchFailure extends UpdatedBatchJobCounts {}
