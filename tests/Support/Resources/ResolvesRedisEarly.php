<?php

// Test provider that boots before Moonrise's, as another package's can, and resolves the Redis manager, which keeps
// the database.redis config it was built with.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Illuminate\Support\ServiceProvider;

final class ResolvesRedisEarly extends ServiceProvider
{
    public function boot(): void
    {
        $this->app['redis'];
    }
}
