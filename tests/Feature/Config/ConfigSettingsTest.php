<?php

// Feature tests for the moonrise.config settings: which config version this process runs, so an app (or the
// fixture's probe) can show the version and hash without ever showing a value.

namespace Moonrise\Runtime\Tests\Feature\Config;

use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ConfigSettingsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        putenv('MOONRISE_CONFIG_PARAMETERS=/moonrise/a1b2c3/config/v4/0,/moonrise/a1b2c3/config/v4/1');
        putenv('MOONRISE_CONFIG_SHA256='.str_repeat('ab', 32));
    }

    protected function tearDown(): void
    {
        putenv('MOONRISE_CONFIG_PARAMETERS');
        putenv('MOONRISE_CONFIG_SHA256');

        parent::tearDown();
    }

    #[Test]
    public function the_config_reference_is_readable_from_config(): void
    {
        $this->refreshApplication();

        $this->assertSame('/moonrise/a1b2c3/config/v4/0,/moonrise/a1b2c3/config/v4/1', config('moonrise.config.parameters'));
        $this->assertSame(str_repeat('ab', 32), config('moonrise.config.sha256'));
    }
}
