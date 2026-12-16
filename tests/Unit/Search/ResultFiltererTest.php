<?php

namespace Tests\Unit\Search;

use App\Services\Search\FilterCriteria;
use App\Services\Search\ResultFilterer;
use App\Services\Search\SourceTierEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResultFiltererTest extends TestCase
{
    use RefreshDatabase;

    private ResultFilterer $filterer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filterer = new ResultFilterer(new SourceTierEvaluator);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function makeResult(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Heathrow Airport strike disruption hits travel',
            'url' => 'https://www.reuters.com/story-1',
            'source' => 'Reuters',
            'domain' => 'reuters.com',
            'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
            'date' => '2026-05-14',
            'engine' => 'Google News',
        ], $overrides);
    }

    private function criteria(array $overrides = []): FilterCriteria
    {
        return new FilterCriteria(
            code: $overrides['code'] ?? 'LHR',
            airportName: $overrides['airportName'] ?? 'London Heathrow Airport',
            city: $overrides['city'] ?? 'London',
            countryName: $overrides['countryName'] ?? 'United Kingdom',
            date: $overrides['date'] ?? '2026-05-14',
            countryMode: $overrides['countryMode'] ?? false,
            countryAirportCodes: $overrides['countryAirportCodes'] ?? [],
            metroAirportCodes: $overrides['metroAirportCodes'] ?? [],
        );
    }

    public function test_dedupe_removes_duplicate_and_empty_urls(): void
    {
        $results = $this->filterer->dedupe([
            $this->makeResult(),
            $this->makeResult(['url' => 'https://www.reuters.com/story-1/']),
            $this->makeResult(['url' => '']),
            $this->makeResult(['url' => 'https://www.reuters.com/story-2']),
        ]);

        $this->assertCount(2, $results);
    }

    public function test_keeps_reputable_airport_strike_result(): void
    {
        $filtered = $this->filterer->filter([$this->makeResult()], $this->criteria());

        $this->assertCount(1, $filtered);
        $this->assertSame('Reputable', $filtered[0]['tierLabel']);
        $this->assertGreaterThanOrEqual(40, $filtered[0]['score']);
    }

    public function test_drops_result_without_event_category(): void
    {
        $filtered = $this->filterer->filter([$this->makeResult([
            'title' => 'Heathrow Airport opens new lounge',
            'snippet' => 'London Heathrow Airport unveiled a new lounge for passengers at LHR',
        ])], $this->criteria());

        $this->assertCount(0, $filtered);
    }

    public function test_unverified_result_kept_only_when_location_date_and_circumstances_match(): void
    {
        $inWindow = $this->makeResult([
            'domain' => 'unknown-travel-news.example.com',
            'url' => 'https://unknown-travel-news.example.com/lhr-strike',
        ]);
        $outOfWindow = $this->makeResult([
            'domain' => 'unknown-travel-news.example.com',
            'url' => 'https://unknown-travel-news.example.com/lhr-strike-old',
            'date' => '2026-03-01',
        ]);

        $filtered = $this->filterer->filter([$inWindow, $outOfWindow], $this->criteria());

        $this->assertCount(1, $filtered);
        $this->assertSame('Unverified', $filtered[0]['tierLabel']);
    }

    public function test_country_mode_keeps_country_results_and_rejects_other_countries(): void
    {
        $germany = $this->makeResult([
            'title' => 'Germany airports strike disruption hits flights',
            'snippet' => 'Flights cancelled across Germany airports amid ATC strike, FRA Frankfurt Airport affected',
            'url' => 'https://www.reuters.com/de-1',
        ]);

        $filtered = $this->filterer->filter(
            [$germany, $this->makeResult()],
            $this->criteria([
                'code' => '',
                'airportName' => 'Germany',
                'city' => null,
                'countryName' => 'Germany',
                'countryMode' => true,
                'countryAirportCodes' => ['FRA', 'MUC'],
            ])
        );

        $this->assertCount(1, $filtered);
        $this->assertStringContainsString('Germany airports', $filtered[0]['title']);
    }

    public function test_metro_cluster_result_kept_for_sibling_airport(): void
    {
        $sibling = $this->makeResult([
            'title' => 'Sabiha Gokcen Airport strike disruption',
            'snippet' => 'Flights at SAW cancelled amid Istanbul airport strike action',
            'url' => 'https://www.reuters.com/saw-1',
        ]);

        $filtered = $this->filterer->filter([$sibling], $this->criteria([
            'code' => 'IST',
            'airportName' => 'İstanbul Airport',
            'city' => 'Istanbul',
            'countryName' => 'Türkiye',
            'metroAirportCodes' => ['SAW'],
        ]));

        $this->assertCount(1, $filtered);
    }

    public function test_official_results_sort_before_reputable(): void
    {
        $reputable = $this->makeResult();
        $official = $this->makeResult([
            'domain' => 'caa.co.uk',
            'url' => 'https://www.caa.co.uk/story-1',
            'source' => 'CAA',
        ]);

        $filtered = $this->filterer->filter([$reputable, $official], $this->criteria());

        $this->assertCount(2, $filtered);
        $this->assertSame('Official', $filtered[0]['tierLabel']);
    }
}
