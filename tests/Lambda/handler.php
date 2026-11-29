<?php

// Bref function handler for the local Lambda test only: reports what PHP sees after moonrise-env merged the bundle
// and Bref resolved its bref-ssm: references. It returns the test's own canaries, never anything real.

return fn (mixed $event): array => [
    'merged' => getenv('FIXTURE_MERGED'),
    'app_key' => getenv('APP_KEY'),
    'config_sha256' => getenv('MOONRISE_CONFIG_SHA256'),
];
