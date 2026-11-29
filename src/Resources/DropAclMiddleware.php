<?php

// An aws-sdk-php init-step middleware that removes the ACL and the Grant* parameters from PutObject,
// CreateMultipartUpload and CopyObject before they are serialized (M6-D1). Moonrise's buckets are
// bucket-owner-enforced, which refuses an upload carrying either, and Flysystem always passes an ACL: a visibility
// converter cannot drop it (an empty string still sends an empty x-amz-acl), only removing the parameter can.

namespace Moonrise\Runtime\Resources;

use Aws\CommandInterface;
use Aws\S3\S3ClientInterface;
use Psr\Http\Message\RequestInterface;

final class DropAclMiddleware
{
    public const string NAME = 'moonrise-drop-acl';

    private const array OPERATIONS = ['PutObject', 'CreateMultipartUpload', 'CopyObject'];

    private const array ACL_PARAMETERS = ['ACL', 'GrantFullControl', 'GrantRead', 'GrantReadACP', 'GrantWriteACP'];

    /**
     * Only commands for these buckets lose their ACL: a client an app shares between disks keeps every other
     * bucket's.
     *
     * @param  list<string>  $buckets
     */
    public static function addTo(S3ClientInterface $client, array $buckets): void
    {
        $handlers = $client->getHandlerList();
        $handlers->remove(self::NAME);
        $handlers->appendInit(self::middleware($buckets), self::NAME);
    }

    /**
     * @param  list<string>  $buckets
     * @return \Closure(callable): \Closure
     */
    private static function middleware(array $buckets): \Closure
    {
        return fn (callable $next): \Closure => function (CommandInterface $command, ?RequestInterface $request = null) use ($next, $buckets) {
            if (in_array($command->getName(), self::OPERATIONS, true) && in_array($command['Bucket'] ?? null, $buckets, true)) {
                foreach (self::ACL_PARAMETERS as $parameter) {
                    unset($command[$parameter]);
                }
            }

            return $next($command, $request);
        };
    }
}
