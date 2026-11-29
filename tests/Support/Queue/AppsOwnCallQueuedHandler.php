<?php

// Test double: an app's own CallQueuedHandler, as an app may bind one in Laravel's place.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Queue\CallQueuedHandler;

final class AppsOwnCallQueuedHandler extends CallQueuedHandler {}
