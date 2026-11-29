<?php

// Unit tests for StreamMasker: a value is masked whole however the stream cuts it (by chunks, or across lines), including one value that starts with another (a base URL and a URL with a token after it): nothing is emitted while a longer value could still complete.

namespace Moonrise\Runtime\Tests\Unit\Lambda;

use Moonrise\Runtime\Lambda\StreamMasker;
use Moonrise\Runtime\Logging\OutputMask;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StreamMaskerTest extends TestCase
{
    private string $emitted = '';

    #[Test]
    public function a_value_cut_across_chunks_and_lines_is_masked_whole(): void
    {
        $masker = $this->masker(['KEY' => "line-one-secret\nline-two-secret"]);

        foreach (['before line-one', "-secret\nline-tw", 'o-secret after'] as $chunk) {
            $masker->append($chunk);
        }
        $masker->flush();

        $this->assertSame('before [KEY] after', $this->emitted);
    }

    #[Test]
    public function a_value_that_starts_with_another_is_masked_as_the_longer_one(): void
    {
        $masker = $this->masker(['BASE_URL' => 'https://service.example', 'AUTH_URL' => 'https://service.example?token=secret-token']);

        $masker->append('calling https://service.example');
        $masker->append('?token=secret-token now');
        $masker->append(' and https://service.example alone');
        $masker->flush();

        $this->assertSame('calling [AUTH_URL] now and [BASE_URL] alone', $this->emitted);
        $this->assertStringNotContainsString('secret-token', $this->emitted);
    }

    /** @param array<string, string> $environment */
    private function masker(array $environment): StreamMasker
    {
        return new StreamMasker(new OutputMask($environment), function (string $text): void {
            $this->emitted .= $text;
        });
    }
}
