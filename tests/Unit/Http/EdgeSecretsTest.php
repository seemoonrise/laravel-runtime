<?php

// Unit tests for EdgeSecrets: the accepted slots are read from MOONRISE_EDGE_SECRET and MOONRISE_EDGE_SECRET_PREVIOUS, an empty or unresolved bref-ssm: value is no secret, and the object never holds a secret's text, so dumping it shows nothing usable.

namespace Moonrise\Runtime\Tests\Unit\Http;

use Illuminate\Config\Repository;
use Moonrise\Runtime\Http\EdgeSecrets;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EdgeSecretsTest extends TestCase
{
    #[Test]
    public function each_configured_slot_is_accepted_and_nothing_else(): void
    {
        $secrets = EdgeSecrets::fromConfig($this->config('slot-a-secret', 'slot-b-secret'));

        $this->assertTrue($secrets->isConfigured());
        $this->assertTrue($secrets->accepts('slot-a-secret'));
        $this->assertTrue($secrets->accepts('slot-b-secret'));
        $this->assertFalse($secrets->accepts(''));
        $this->assertFalse($secrets->accepts('slot-a-secret '));
        $this->assertFalse($secrets->accepts('SLOT-A-SECRET'));
    }

    #[Test]
    public function empty_and_unresolved_values_are_no_secret(): void
    {
        $this->assertFalse(EdgeSecrets::fromConfig($this->config(null, null))->isConfigured());
        $this->assertFalse(EdgeSecrets::fromConfig($this->config('', ''))->isConfigured());
        $this->assertFalse(EdgeSecrets::fromConfig($this->config('bref-ssm:/moonrise/abc123/edge-secret', null))->isConfigured());
        $this->assertFalse(EdgeSecrets::fromConfig($this->config('bref-ssm:/moonrise/abc123/edge-secret', null))->accepts('bref-ssm:/moonrise/abc123/edge-secret'));
    }

    #[Test]
    public function the_object_never_holds_a_secrets_text(): void
    {
        $secrets = EdgeSecrets::fromConfig($this->config('slot-a-secret', 'slot-b-secret'));

        $dumped = print_r($secrets, true).var_export($secrets, true).serialize($secrets);

        $this->assertStringNotContainsString('slot-a-secret', $dumped);
        $this->assertStringNotContainsString('slot-b-secret', $dumped);
    }

    private function config(?string $current, ?string $previous): Repository
    {
        return new Repository(['moonrise' => ['edge' => ['secret' => $current, 'previous_secret' => $previous]]]);
    }
}
