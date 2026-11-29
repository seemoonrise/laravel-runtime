<?php

// The queue connection the queue Lambdas consume, and so the one dead letters are collected through: with the "moonrise" router as the default, its concrete SQS connection (moonrise.lambda.queue_connection); otherwise the default connection itself.

namespace Moonrise\Runtime\Queue;

use Illuminate\Contracts\Config\Repository as Config;

final class LambdaQueueConnection
{
    /** The config key whose value names that connection. */
    public static function configKey(Config $config): string
    {
        $default = $config->get('queue.default');

        return $config->get("queue.connections.{$default}.driver") === RoutingConnector::DRIVER ? 'moonrise.lambda.queue_connection' : 'queue.default';
    }

    public static function name(Config $config): string
    {
        return (string) $config->get(self::configKey($config));
    }
}
