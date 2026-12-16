<?php

namespace Tests\Unit\Search;

use App\Services\Search\AirportNameNormalizer;
use PHPUnit\Framework\TestCase;

class AirportNameNormalizerTest extends TestCase
{
    public function test_turkish_dotless_i_is_normalized(): void
    {
        $this->assertSame('Istanbul Airport', AirportNameNormalizer::normalize('İstanbul Airport'));
        $this->assertSame('Istanbul', AirportNameNormalizer::normalize('Istanbul'));
    }

    public function test_european_diacritics_are_folded(): void
    {
        $this->assertSame('Sao Paulo Guarulhos', AirportNameNormalizer::normalize('São Paulo Guarulhos'));
        $this->assertSame('Zurich', AirportNameNormalizer::normalize('Zürich'));
        $this->assertSame('Koln', AirportNameNormalizer::normalize('Köln'));
    }

    public function test_plain_ascii_is_unchanged_apart_from_trim(): void
    {
        $this->assertSame('London Heathrow Airport', AirportNameNormalizer::normalize('  London Heathrow Airport '));
    }
}
