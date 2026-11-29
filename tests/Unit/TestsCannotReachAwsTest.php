<?php

// A tripwire for the guard that keeps this suite's tests away from real AWS: phpunit.xml points the SDK's shared config and credentials files at /dev/null, and tests/bootstrap.php turns off the instance metadata service (PHPUnit would turn an <env> value of "true" into "1", which the SDK does not read as "off"). If any of the three goes, this fails, and a client built from config alone would find the developer's own region and keys.

declare(strict_types=1);

namespace Moonrise\Runtime\Tests\Unit;

use Aws\S3\S3Client;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TestsCannotReachAwsTest extends TestCase
{
    #[Test]
    public function the_sdk_is_pointed_away_from_every_local_aws_setting(): void
    {
        $this->assertSame(['/dev/null', '/dev/null', 'true'], [getenv('AWS_CONFIG_FILE'), getenv('AWS_SHARED_CREDENTIALS_FILE'), getenv('AWS_EC2_METADATA_DISABLED')]);
    }

    #[Test]
    public function a_client_built_from_config_alone_has_no_region_and_sends_nothing(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new S3Client(['version' => 'latest']);
    }
}
