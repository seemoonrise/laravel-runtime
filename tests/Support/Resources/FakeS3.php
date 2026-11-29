<?php

// Test double: an in-memory S3 behind aws-sdk-php's `handler` option, so every request an S3 disk makes (serialized,
// headers included) is seen and answered without leaving the process: PutObject, the multipart calls, HeadObject,
// CopyObject and GetObjectAcl. No container and no third-party server: aws-sdk-php (Apache-2.0) is already a dev
// dependency.

namespace Moonrise\Runtime\Tests\Support\Resources;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

final class FakeS3
{
    /** @var list<array{operation: string, bucket: string, key: string, headers: array<string, string>}> */
    public array $requests = [];

    /** @var array<string, int> "bucket/key" => size */
    private array $objects = [];

    public function handler(): \Closure
    {
        return fn (CommandInterface $command, RequestInterface $request): PromiseInterface => $this->answer($command, $request);
    }

    /** @return list<string> */
    public function operations(?string $bucket = null): array
    {
        return array_column($this->requestsTo($bucket), 'operation');
    }

    /** @return list<string> the operations that carried an ACL: an x-amz-acl or an x-amz-grant-* header */
    public function operationsWithAcl(?string $bucket = null): array
    {
        return array_column(array_values(array_filter($this->requestsTo($bucket), fn (array $request): bool => self::carriesAnAcl($request['headers']))), 'operation');
    }

    /** @param array<string, string> $headers */
    private static function carriesAnAcl(array $headers): bool
    {
        return array_filter(array_keys($headers), fn (string $name): bool => $name === 'x-amz-acl' || str_starts_with($name, 'x-amz-grant-')) !== [];
    }

    /** @return list<array{operation: string, bucket: string, key: string, headers: array<string, string>}> */
    private function requestsTo(?string $bucket): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => $bucket === null || $request['bucket'] === $bucket));
    }

    private function answer(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $operation = $command->getName();
        $address = ($command['Bucket'] ?? '').'/'.($command['Key'] ?? '');
        $this->requests[] = [
            'operation' => $operation,
            'bucket' => (string) ($command['Bucket'] ?? ''),
            'key' => (string) ($command['Key'] ?? ''),
            'headers' => array_map(fn (array $values): string => implode(',', $values), array_change_key_case($request->getHeaders(), CASE_LOWER)),
        ];

        return match ($operation) {
            'PutObject' => $this->stored($address, $request->getBody()->getSize() ?? 0),
            'CreateMultipartUpload' => Create::promiseFor(new Result(['UploadId' => 'upload-1', 'Bucket' => $command['Bucket'], 'Key' => $command['Key']])),
            'UploadPart' => Create::promiseFor(new Result(['ETag' => '"part-'.$command['PartNumber'].'"'])),
            'CompleteMultipartUpload' => $this->stored($address, 1),
            'HeadObject' => isset($this->objects[$address]) ? Create::promiseFor(new Result(['ContentLength' => $this->objects[$address]])) : $this->notFound($command, $request),
            'CopyObject' => $this->stored($address, $this->objects[ltrim(rawurldecode((string) $command['CopySource']), '/')] ?? 0),
            'GetObjectAcl' => Create::promiseFor(new Result(['Grants' => [], 'Owner' => ['ID' => 'owner']])),
            default => Create::promiseFor(new Result([])),
        };
    }

    private function stored(string $address, int $size): PromiseInterface
    {
        $this->objects[$address] = $size;

        return Create::promiseFor(new Result(['ETag' => '"etag"']));
    }

    private function notFound(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        return Create::rejectionFor(new S3Exception('NotFound', $command, ['code' => 'NotFound', 'response' => new Response(404), 'request' => $request]));
    }
}
