<?php

// Test double: an app provider whose boot() throws, as app code reaching for a connection the runtime could not register would, so a test can show the runtime's register()-time log lines are already written.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class FailsWhileBooting extends ServiceProvider
{
    public function boot(): void
    {
        throw new RuntimeException('an app provider failed while booting');
    }
}
