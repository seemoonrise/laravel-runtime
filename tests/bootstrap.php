<?php

// Loads the suite and turns off the AWS SDK's instance metadata lookup before any test runs. It is set here, not in phpunit.xml: PHPUnit turns an <env> value of "true" into "1", and the SDK takes only the word "true" as off. phpunit.xml points the SDK's shared config and credentials files at /dev/null; TestsCannotReachAwsTest trips if any of the three goes.

declare(strict_types=1);

putenv('AWS_EC2_METADATA_DISABLED=true');
$_ENV['AWS_EC2_METADATA_DISABLED'] = $_SERVER['AWS_EC2_METADATA_DISABLED'] = 'true';

require __DIR__.'/../vendor/autoload.php';
