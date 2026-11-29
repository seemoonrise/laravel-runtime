<?php

// Builds the "moonrise" routing queue connection: its placements from MOONRISE_QUEUE_ROUTES when the compiler wrote
// them (QueueRoutes, M5-D2), otherwise from its config entry in config/queue.php.

namespace Moonrise\Runtime\Queue;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\Connectors\ConnectorInterface;
use InvalidArgumentException;

final readonly class RoutingConnector implements ConnectorInterface
{
    public const string DRIVER = 'moonrise';

    public function __construct(
        private QueueFactory $queues,
        private Config $config,
    ) {}

    public function connect(array $config): RoutingQueue
    {
        $this->refuseAfterCommit($config);

        return new RoutingQueue(
            $this->queues,
            self::placements($this->config, $config),
            $config['queue'] ?? 'default',
            new SqsLimits($this->config),
        );
    }

    /**
     * The router's placement map, checked the same way at boot (so a bad route stops the process) and on connect.
     *
     * @param  array<string, mixed>  $connection  the "moonrise" connection's own config
     */
    public static function placements(Config $config, array $connection): PlacementMap
    {
        return PlacementMap::fromConfig(QueueRoutes::fromConfig($config)->routeConfig($connection), ...self::routerNames($config));
    }

    /**
     * The router hands each push straight to a concrete connection, which applies its own after_commit. A setting
     * here would be silently ignored, so it is refused instead.
     */
    private function refuseAfterCommit(array $config): void
    {
        if (! ($config['after_commit'] ?? false)) {
            return;
        }

        throw new InvalidArgumentException(
            'Moonrise: set after_commit on the concrete connections (redis, sqs, ...), not on the "moonrise" router.'
        );
    }

    /** @return list<string> Every connection using this driver; none of them may be a routing target. */
    private static function routerNames(Config $config): array
    {
        $connections = $config->get('queue.connections', []);

        return array_keys(array_filter(
            $connections,
            fn (array $connection) => ($connection['driver'] ?? null) === self::DRIVER,
        ));
    }
}
