<?php

// Queue connector for tests: every connection it builds is a fresh RecordingQueue.

namespace Moonrise\Runtime\Tests\Support;

use Illuminate\Queue\Connectors\ConnectorInterface;

final class RecordingConnector implements ConnectorInterface
{
    public function connect(array $config): RecordingQueue
    {
        return new RecordingQueue;
    }
}
