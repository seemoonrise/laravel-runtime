<?php

// Unit tests for OutputMask (extracted from ConfigCache): every environment value of 6 or more characters is replaced by its name in text Moonrise shows, longest first, so a value inside another is never half revealed; shorter values are left (too common to mask without garbling the text).

namespace Moonrise\Runtime\Tests\Unit\Logging;

use Moonrise\Runtime\Logging\OutputMask;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OutputMaskTest extends TestCase
{
    #[Test]
    public function values_of_six_characters_or_more_become_their_names(): void
    {
        $mask = new OutputMask(['DB_PASSWORD' => 'hunter', 'SHORT' => 'abc12', 'API_KEY' => 'sk-live-123456']);

        $this->assertSame('login failed for [DB_PASSWORD] with key [API_KEY], abc12 kept', $mask->apply('login failed for hunter with key sk-live-123456, abc12 kept'));
    }

    #[Test]
    public function a_longer_value_is_masked_before_one_it_contains(): void
    {
        $mask = new OutputMask(['INNER' => 'secret', 'OUTER' => 'my-secret-value']);

        $this->assertSame('[OUTER] and [INNER]', $mask->apply('my-secret-value and secret'));
    }
}
