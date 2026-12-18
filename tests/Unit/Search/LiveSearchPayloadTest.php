<?php

namespace Tests\Unit\Search;

use App\Services\Search\LiveSearchPayload;
use PHPUnit\Framework\TestCase;

class LiveSearchPayloadTest extends TestCase
{
    public function test_to_array_matches_cached_payload_shape(): void
    {
        $payload = new LiveSearchPayload(
            airportCode: 'LHR',
            airportName: 'London Heathrow Airport',
            countryCode: 'GB',
            countryName: 'United Kingdom',
            countryMode: false,
            date: '2026-05-14',
            results: [['title' => 'Story']],
            totalFound: 1,
            perEngine: ['Google News' => 1],
            engineErrors: [],
            filteredOutCount: 2,
            filteredOutReasons: ['wrong_location' => 1, 'no_event_category' => 1],
            localEvents: [],
            analysis: ['recommendation' => 'Verify.'],
            searchedAt: '2026-05-14 09:00:00',
        );

        $array = $payload->toArray();

        $this->assertSame('LHR', $array['airportCode']);
        $this->assertSame(1, $array['totalFound']);
        $this->assertSame(['Google News' => 1], $array['perEngine']);
        $this->assertSame(['wrong_location' => 1, 'no_event_category' => 1], $array['filteredOutReasons']);
        $this->assertArrayHasKey('analysis', $array);
        $this->assertArrayHasKey('searchedAt', $array);
    }
}
