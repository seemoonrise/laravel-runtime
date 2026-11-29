<?php

// Builds CheckpointDatabaseQueue connections, like Laravel's DatabaseConnector builds DatabaseQueue ones.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Connectors\ConnectorInterface;

final readonly class CheckpointConnector implements ConnectorInterface
{
    public function __construct(private ConnectionResolverInterface $connections) {}

    public function connect(array $config): CheckpointDatabaseQueue
    {
        return new CheckpointDatabaseQueue(
            $this->connections->connection($config['connection'] ?? null),
            $config['table'],
            $config['queue'],
            $config['retry_after'] ?? 60,
            $config['after_commit'] ?? null,
        );
    }
}
