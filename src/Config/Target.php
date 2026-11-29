<?php

// Where a Moonrise process runs: an ECS container (ECS sets ECS_CONTAINER_METADATA_URI_V4) or Lambda (Lambda sets
// AWS_LAMBDA_FUNCTION_NAME). The two start differently (M3-D8), so an unrecognisable place fails closed.

namespace Moonrise\Runtime\Config;

use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;

enum Target: string
{
    case Container = 'container';
    case Lambda = 'lambda';

    private const string CONTAINER_MARKER = 'ECS_CONTAINER_METADATA_URI_V4';

    private const string LAMBDA_MARKER = 'AWS_LAMBDA_FUNCTION_NAME';

    /** @param array<string, string> $environment */
    public static function detect(array $environment): self
    {
        $isContainer = ($environment[self::CONTAINER_MARKER] ?? '') !== '';
        $isLambda = ($environment[self::LAMBDA_MARKER] ?? '') !== '';

        return match (true) {
            $isContainer && ! $isLambda => self::Container,
            $isLambda && ! $isContainer => self::Lambda,
            default => throw ConfigLoadFailed::because(
                'cannot tell whether this is an ECS container or Lambda: exactly one of '
                .self::CONTAINER_MARKER.' and '.self::LAMBDA_MARKER.' must be set.'
            ),
        };
    }
}
