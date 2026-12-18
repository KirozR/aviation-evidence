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
            date: array_key_exists('date', $overrides) ? $overrides['date'] : '2026-05-14',
            countryMode: $overrides['countryMode'] ?? false,
            countryAirportCodes: $overrides['countryAirportCodes'] ?? [],
            metroAirportCodes: $overrides['metroAirportCodes'] ?? [],
            regionAliases: $overrides['regionAliases'] ?? [],
            dateTo: $overrides['dateTo'] ?? null,
            eventTypes: $overrides['eventTypes'] ?? [],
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

    public function test_undated_search_drops_results_older_than_180_days(): void
    {
        $recent = $this->makeResult([
            'date' => now()->subDays(10)->toDateString(),
        ]);
        $old = $this->makeResult([
            'url' => 'https://www.reuters.com/story-old',
            'date' => now()->subDays(400)->toDateString(),
        ]);

        $filtered = $this->filterer->filter([$old, $recent], $this->criteria(['date' => null]));

        $this->assertCount(1, $filtered);
        $this->assertSame('https://www.reuters.com/story-1', $filtered[0]['url']);
    }

    public function test_dated_search_drops_wrong_city_only_result(): void
    {
        $manchester = $this->makeResult([
            'title' => 'Manchester Airport chaos as flights cancelled',
            'url' => 'https://www.manchestereveningnews.co.uk/man-1',
            'domain' => 'manchestereveningnews.co.uk',
            'source' => 'Manchester Evening News',
            'snippet' => 'More than 40 flights cancelled and delays mount amid UK travel disruption at Manchester Airport',
            'date' => '2026-05-15',
        ]);

        $filtered = $this->filterer->filter([$manchester], $this->criteria());

        $this->assertCount(0, $filtered);
    }

    public function test_country_name_without_scope_wording_dropped_in_airport_mode(): void
    {
        $generic = $this->makeResult([
            'title' => 'UK travel disruption hits flights',
            'url' => 'https://www.reuters.com/generic-1',
            'snippet' => 'Flights cancelled and delayed amid United Kingdom travel disruption at airports',
        ]);

        $filtered = $this->filterer->filter([$generic], $this->criteria());

        $this->assertCount(0, $filtered);
    }

    public function test_country_name_with_scope_wording_kept_in_airport_mode(): void
    {
        $scoped = $this->makeResult([
            'title' => 'United Kingdom airspace closed nationwide',
            'url' => 'https://www.reuters.com/scoped-1',
            'snippet' => 'Airspace closed nationwide across the United Kingdom and flights were cancelled',
        ]);

        $filtered = $this->filterer->filter([$scoped], $this->criteria());

        $this->assertCount(1, $filtered);
    }

    public function test_region_alias_keeps_dmv_result_for_iad(): void
    {
        $dmv = $this->makeResult([
            'title' => 'Ground stops issued at all main airports across the DMV for stormy weather',
            'url' => 'https://wjla.com/news/local/ground-stops-dmv',
            'domain' => 'wjla.com',
            'source' => 'WJLA',
            'snippet' => 'Ground stops issued at all main airports across the DMV for stormy weather',
            'date' => '2026-07-28',
        ]);

        $filtered = $this->filterer->filter([$dmv], $this->criteria([
            'code' => 'IAD',
            'airportName' => 'Washington Dulles International Airport',
            'city' => 'Dulles',
            'countryName' => 'United States',
            'date' => '2026-07-28',
            'metroAirportCodes' => ['DCA', 'BWI'],
            'regionAliases' => ['DMV', 'Washington DC'],
        ]));

        $this->assertCount(1, $filtered);
        $this->assertSame('Local news', $filtered[0]['tierLabel']);
    }

    public function test_region_alias_allows_unverified_dmv_result_for_iad(): void
    {
        $dmv = $this->makeResult([
            'title' => 'Ground stops across the DMV halt flights in stormy weather',
            'url' => 'https://unknown-travel-news.example.com/dmv-storm',
            'domain' => 'unknown-travel-news.example.com',
            'source' => 'Unknown Travel News',
            'snippet' => 'Ground stops issued at airports across the DMV for stormy weather, flights cancelled',
            'date' => '2026-07-28',
        ]);

        $filtered = $this->filterer->filter([$dmv], $this->criteria([
            'code' => 'IAD',
            'airportName' => 'Washington Dulles International Airport',
            'city' => 'Dulles',
            'countryName' => 'United States',
            'date' => '2026-07-28',
            'metroAirportCodes' => ['DCA', 'BWI'],
            'regionAliases' => ['DMV', 'Washington DC'],
        ]));

        $this->assertCount(1, $filtered);
        $this->assertSame('Unverified', $filtered[0]['tierLabel']);
    }

    public function test_fake_airport_domain_is_unverified_not_official_and_ranks_below_reuters(): void
    {
        $fake = $this->makeResult([
            'title' => 'Heathrow Airport strike disruption hits travel',
            'url' => 'https://fakeheathrownews.com/story-9',
            'domain' => 'fakeheathrownews.com',
            'source' => 'Fake Heathrow News',
            'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
        ]);
        $reuters = $this->makeResult();

        $filtered = $this->filterer->filter([$fake, $reuters], $this->criteria());

        $this->assertCount(2, $filtered);
        $this->assertSame('https://www.reuters.com/story-1', $filtered[0]['url']);
        $this->assertSame('Unverified', $filtered[1]['tierLabel']);
    }

    public function test_range_search_uses_date_from_minus_7_through_date_to_plus_30(): void
    {
        $criteria = $this->criteria([
            'date' => '2026-06-05',
            'dateTo' => '2026-06-07',
        ]);

        $make = fn (string $url, string $date) => $this->makeResult([
            'url' => $url,
            'date' => $date,
        ]);

        $filtered = $this->filterer->filter([
            $make('https://www.reuters.com/too-early', '2026-05-28'),
            $make('https://www.reuters.com/earliest-kept', '2026-05-29'),
            $make('https://www.reuters.com/inside-range', '2026-06-06'),
            $make('https://www.reuters.com/latest-kept', '2026-07-07'),
            $make('https://www.reuters.com/too-late', '2026-07-08'),
        ], $criteria);

        $urls = array_column($filtered, 'url');
        sort($urls);

        $this->assertSame([
            'https://www.reuters.com/earliest-kept',
            'https://www.reuters.com/inside-range',
            'https://www.reuters.com/latest-kept',
        ], $urls);
    }

    public function test_platform_host_is_not_trusted_and_real_publisher_is_resolved_from_domain(): void
    {
        $googleRedirect = $this->makeResult([
            'url' => 'https://news.google.com/rss/articles/redirect-1',
            'source' => 'Reuters',
            'domain' => 'www.reuters.com',
        ]);
        $platformOnly = $this->makeResult([
            'url' => 'https://news.google.com/rss/articles/platform-1',
            'source' => 'Google News',
            'domain' => 'news.google.com',
        ]);

        $filtered = $this->filterer->filter([$googleRedirect, $platformOnly], $this->criteria());

        $this->assertCount(2, $filtered);
        $byUrl = [];
        foreach ($filtered as $item) {
            $byUrl[$item['url']] = $item;
        }

        $real = $byUrl['https://news.google.com/rss/articles/redirect-1'];
        $this->assertSame('Reputable', $real['tierLabel']);
        $this->assertSame('reuters.com', $real['publisherDomain']);
        $this->assertSame('Reuters', $real['publisherName']);
        $this->assertTrue($real['publisherResolved']);
        $this->assertSame('https://news.google.com/rss/articles/redirect-1', $real['linkUrl']);

        $platform = $byUrl['https://news.google.com/rss/articles/platform-1'];
        $this->assertSame('Unverified', $platform['tierLabel']);
        $this->assertSame('Publisher not identified', $platform['publisherName']);
        $this->assertFalse($platform['publisherResolved']);
        $this->assertNull($platform['publisherDomain']);
    }

    public function test_event_types_criterion_requires_matching_category(): void
    {
        $strike = $this->makeResult();
        $weather = $this->makeResult([
            'title' => 'Heathrow Airport storm grounds flights',
            'url' => 'https://www.reuters.com/weather-1',
            'snippet' => 'Heathrow Airport flights cancelled amid severe storms and flooding',
        ]);

        $filtered = $this->filterer->filter([$strike, $weather], $this->criteria([
            'eventTypes' => ['strike'],
        ]));

        $this->assertCount(1, $filtered);
        $this->assertStringContainsString('strike', $filtered[0]['title']);
    }

    public function test_missing_date_on_dated_search_is_kept_flagged_and_never_gets_window_credit(): void
    {
        // Criteria date is 2026-05-14. 2026-06-10 is inside the +30 day
        // publication window but far from the searched date (no +15 bonus),
        // so the only difference to an otherwise identical undated row is
        // the missing-date penalty.
        $datedFar = $this->makeResult([
            'url' => 'https://www.reuters.com/far-inside-window',
            'date' => '2026-06-10',
        ]);
        $undated = $this->makeResult([
            'url' => 'https://www.reuters.com/no-date',
            'date' => null,
        ]);

        $filtered = $this->filterer->filter([$undated, $datedFar], $this->criteria());

        $byUrl = collect($filtered)->keyBy('url');
        $this->assertTrue($byUrl['https://www.reuters.com/no-date']['dateMissing']);
        $this->assertFalse($byUrl['https://www.reuters.com/far-inside-window']['dateMissing']);
        $this->assertSame(10, $byUrl['https://www.reuters.com/far-inside-window']['score'] - $byUrl['https://www.reuters.com/no-date']['score']);
        $this->assertSame('https://www.reuters.com/far-inside-window', $filtered[0]['url']);
    }

    public function test_undated_search_penalizes_missing_date_below_equal_dated_result(): void
    {
        $dated = $this->makeResult([
            'url' => 'https://www.reuters.com/recent-dated',
            'date' => now()->subDays(10)->toDateString(),
        ]);
        $undated = $this->makeResult([
            'url' => 'https://www.reuters.com/undated',
            'date' => null,
        ]);

        $filtered = $this->filterer->filter([$undated, $dated], $this->criteria(['date' => null]));

        $this->assertCount(2, $filtered);
        $this->assertSame('https://www.reuters.com/recent-dated', $filtered[0]['url']);
        $this->assertFalse($filtered[0]['dateMissing']);
        $this->assertTrue($filtered[1]['dateMissing']);
        $this->assertSame(10, $filtered[0]['score'] - $filtered[1]['score']);
    }

    public function test_unverified_missing_date_result_is_kept_as_flagged_lead_on_dated_search(): void
    {
        $lead = $this->makeResult([
            'domain' => 'unknown-travel-news.example.com',
            'url' => 'https://unknown-travel-news.example.com/lhr-undated',
            'source' => 'Unknown Travel News',
            'date' => null,
        ]);

        $filtered = $this->filterer->filter([$lead], $this->criteria());

        $this->assertCount(1, $filtered);
        $this->assertSame('Unverified', $filtered[0]['tierLabel']);
        $this->assertTrue($filtered[0]['dateMissing']);
        $this->assertNull($filtered[0]['date']);
    }
}
