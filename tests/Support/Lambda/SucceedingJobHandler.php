<?php

// A raw queue job handler that does nothing and succeeds.

namespace Moonrise\Runtime\Tests\Support\Lambda;

final class SucceedingJobHandler
{
    public function fire($job, $data): void {}
}
