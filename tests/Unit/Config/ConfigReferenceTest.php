<?php

// Unit tests for ConfigReference: which config version a process loads, from MOONRISE_CONFIG_PARAMETERS (the chunk
// parameter names, comma-separated, in index order) and MOONRISE_CONFIG_SHA256.

namespace Moonrise\Runtime\Tests\Unit\Config;

use Moonrise\Runtime\Config\ConfigReference;
use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConfigReferenceTest extends TestCase
{
    private const string SHA = '29332adf506b2e3c7c4c63ab3ce2fdd4b7e9e8f6a1c2d3e4f5a6b7c8d9e0f1a2';

    #[Test]
    public function without_either_variable_there_is_no_reference(): void
    {
        $this->assertNull(ConfigReference::fromEnvironment(['PATH' => '/usr/bin']));
    }

    #[Test]
    public function it_reads_the_parameter_names_in_index_order_and_the_hash(): void
    {
        $reference = ConfigReference::fromEnvironment($this->environment('/moonrise/a1b2c3/config/v3/0,/moonrise/a1b2c3/config/v3/1,/moonrise/a1b2c3/config/v3/2'));

        $this->assertSame(['/moonrise/a1b2c3/config/v3/0', '/moonrise/a1b2c3/config/v3/1', '/moonrise/a1b2c3/config/v3/2'], $reference->parameterNames);
        $this->assertSame(self::SHA, $reference->sha256);
    }

    #[Test]
    #[TestWith(['MOONRISE_CONFIG_PARAMETERS', 'MOONRISE_CONFIG_SHA256'])]
    #[TestWith(['MOONRISE_CONFIG_SHA256', 'MOONRISE_CONFIG_PARAMETERS'])]
    public function one_variable_without_the_other_fails(string $present, string $missing): void
    {
        $environment = $this->environment('/moonrise/a1b2c3/config/v3/0');
        unset($environment[$missing]);

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage($missing);

        ConfigReference::fromEnvironment($environment);
    }

    #[Test]
    #[TestWith(['/moonrise/a1b2c3/config/v3/1,/moonrise/a1b2c3/config/v3/0'], 'out of order')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/0,/moonrise/a1b2c3/config/v3/2'], 'a gap')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/1'], 'not starting at 0')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/0,/moonrise/a1b2c3/config/v3/0'], 'repeated')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/0,/moonrise/a1b2c3/config/v4/1'], 'two versions')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/0,/moonrise/zzz999/config/v3/1'], 'two namespaces')]
    #[TestWith(['/elsewhere/a1b2c3/config/v3/0'], 'outside /moonrise')]
    #[TestWith(['/moonrise/a1b2c3/config/v0/0'], 'version 0')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/00'], 'a padded index')]
    #[TestWith(['/moonrise/a1b2c3/config/v3/0, /moonrise/a1b2c3/config/v3/1'], 'a space')]
    #[TestWith([''], 'empty')]
    public function a_malformed_chunk_list_fails(string $parameters): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('MOONRISE_CONFIG_PARAMETERS');

        ConfigReference::fromEnvironment($this->environment($parameters));
    }

    #[Test]
    public function more_than_eight_chunks_fail(): void
    {
        $names = array_map(fn (int $index) => "/moonrise/a1b2c3/config/v3/{$index}", range(0, 8));

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('8');

        ConfigReference::fromEnvironment($this->environment(implode(',', $names)));
    }

    #[Test]
    #[TestWith(['29332ADF506B2E3C7C4C63AB3CE2FDD4B7E9E8F6A1C2D3E4F5A6B7C8D9E0F1A2'])]
    #[TestWith(['29332adf'])]
    #[TestWith(['not-a-hash'])]
    public function a_malformed_hash_fails(string $sha): void
    {
        $environment = $this->environment('/moonrise/a1b2c3/config/v3/0');
        $environment['MOONRISE_CONFIG_SHA256'] = $sha;

        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('MOONRISE_CONFIG_SHA256');

        ConfigReference::fromEnvironment($environment);
    }

    /** @return array<string, string> */
    private function environment(string $parameters): array
    {
        return ['MOONRISE_CONFIG_PARAMETERS' => $parameters, 'MOONRISE_CONFIG_SHA256' => self::SHA];
    }
}
