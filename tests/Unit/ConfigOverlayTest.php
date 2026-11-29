<?php

// Lead ruling PR9: the two ways laying an app's config/moonrise.php over the package's defaults (ConfigOverlay) differs
// from Laravel's one-level merge in what an app could notice, pinned so they stay decisions. An app's empty array over a
// map of defaults keeps the defaults (the old merge emptied the section). A map whose keys are numeric strings has
// integer keys in PHP, so it counts as a list and the app's replaces the default whole.

namespace Moonrise\Runtime\Tests\Unit;

use Moonrise\Runtime\ConfigOverlay;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConfigOverlayTest extends TestCase
{
    #[Test]
    public function an_empty_array_over_a_map_of_defaults_keeps_the_defaults(): void
    {
        $defaults = ['drain' => ['tick_seconds' => 15, 'idle_grace_seconds' => 30]];

        $this->assertSame($defaults, ConfigOverlay::over($defaults, ['drain' => []]));
        $this->assertSame(['drain' => []], array_merge($defaults, ['drain' => []]), 'Laravel\'s one-level merge emptied it');
    }

    #[Test]
    public function a_map_with_numeric_string_keys_is_a_list_and_is_replaced_whole(): void
    {
        $defaults = ['statuses' => ['200' => 'ok', '404' => 'not found']];

        $this->assertSame(['statuses' => [500 => 'error']], ConfigOverlay::over($defaults, ['statuses' => ['500' => 'error']]));
    }

    #[Test]
    public function an_explicit_null_replaces_a_default_and_a_map(): void
    {
        $this->assertSame(['edge' => null], ConfigOverlay::over(['edge' => ['secret' => 'x']], ['edge' => null]));
        $this->assertSame(['edge' => ['secret' => null, 'exempt' => ['up']]], ConfigOverlay::over(['edge' => ['secret' => 'x', 'exempt' => ['up']]], ['edge' => ['secret' => null]]));
    }
}
