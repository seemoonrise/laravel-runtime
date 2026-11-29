<?php

// A raw queue job handler that fails itself inside a database transaction and then rolls the transaction back, taking the failure row it wrote with it.

namespace Moonrise\Runtime\Tests\Support\Lambda;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RolledBackFailureJobHandler
{
    public function fire($job, $data): void
    {
        DB::beginTransaction();
        $job->fail(new RuntimeException('Failed inside a transaction.'));
        DB::rollBack();
    }
}
