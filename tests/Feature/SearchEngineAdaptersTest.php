<?php

namespace Tests\Feature;

use App\Services\Search\Engines\BraveSearchEngine;
use App\Services\Search\Engines\GoogleNewsRssEngine;
use App\Services\Search\Engines\GoogleProgrammableSearchEngine;
use App\Services\Search\Engines\SearXngEngine;
use App\Services\Search\Engines\TavilySearchEngine;
use App\Services\Search\SearchQueryPlan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchEngineAdaptersTest extends TestCase
{
    public function test_google_news_adapter_parses_rss(): void
    {
        $rss = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://www.reuters.com/news-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action</description>
          </item>
        </channel></rss>
        XML;

        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $engine = new GoogleNewsRssEngine;
        $results = $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);

        $this->assertSame('Google News', $engine->getName());
        $this->assertNotEmpty($results);
        $this->assertSame('Heathrow Airport strike disruption hits travel', $results[0]['title']);
        $this->assertSame('www.reuters.com', $results[0]['domain']);
        $this->assertSame('2026-05-14', $results[0]['date']);
    }

    public function test_google_news_adapter_returns_partial_results_when_one_query_fails(): void
    {
        $rss = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://www.reuters.com/news-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action</description>
          </item>
        </channel></rss>
        XML;

        Http::fake([
            'news.google.com/*' => Http::sequence()
                ->push('upstream error', 500)
                ->push($rss, 200)
                ->push($rss, 200)
                ->push($rss, 200)
                ->push($rss, 200),
        ]);

        $engine = new GoogleNewsRssEngine;
        $results = $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);

        $this->assertNotEmpty($results);
        $this->assertSame('Heathrow Airport strike disruption hits travel', $results[0]['title']);
    }

    public function test_google_news_adapter_throws_when_all_queries_fail(): void
    {
        Http::fake(['news.google.com/*' => Http::response('upstream error', 500)]);

        $engine = new GoogleNewsRssEngine;

        $this->expectException(\Throwable::class);

        $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);
    }

    public function test_searxng_adapter_returns_normalized_results(): void
    {
        Http::fake([
            'searxng.test/*' => Http::response(['results' => [[
                'title' => 'Heathrow Airport strike disruption hits travel',
                'url' => 'https://www.reuters.com/searx-1',
                'content' => 'Flights at LHR disrupted amid strike action',
                'publishedDate' => '2026-05-14T09:00:00Z',
            ]]], 200),
        ]);

        $engine = new SearXngEngine('http://searxng.test');
        $results = $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame('SearXNG', $engine->getName());
        $this->assertCount(1, $results);
        $this->assertSame('www.reuters.com', $results[0]['domain']);
    }

    public function test_google_programmable_search_adapter_returns_normalized_results(): void
    {
        Http::fake([
            'www.googleapis.com/customsearch/v1*' => Http::response(['items' => [[
                'title' => 'Heathrow Airport strike disruption hits travel',
                'link' => 'https://www.reuters.com/google-1',
                'snippet' => 'Flights at LHR disrupted amid strike action',
            ]]], 200),
        ]);

        $engine = new GoogleProgrammableSearchEngine('test-key', 'test-cx');
        $results = $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame('Google Search', $engine->getName());
        $this->assertCount(1, $results);
        $this->assertSame('https://www.reuters.com/google-1', $results[0]['url']);
    }

    public function test_brave_search_adapter_returns_normalized_results(): void
    {
        Http::fake([
            'api.search.brave.com/res/v1/web/search*' => Http::response(['web' => ['results' => [[
                'title' => 'Heathrow Airport strike disruption hits travel',
                'url' => 'https://www.reuters.com/brave-1',
                'description' => 'Flights at LHR disrupted amid strike action',
                'page_age' => '2026-05-14T09:00:00Z',
            ]]]], 200),
        ]);

        $engine = new BraveSearchEngine('test-key');
        $results = $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame('Brave Search', $engine->getName());
        $this->assertCount(1, $results);
        $this->assertSame('2026-05-14', $results[0]['date']);
        $this->assertFalse($results[0]['dateMissing']);
    }

    /**
     * @return array<string, string>
     */
    private function queryParams(Request $request): array
    {
        $params = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

        return $params;
    }

    public function test_brave_search_adapter_sends_freshness_and_sensible_defaults(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['web' => ['results' => []]], 200);
        });

        $engine = new BraveSearchEngine('test-key');
        $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            '2026-06-05',
            'Netherlands',
            false,
            new SearchQueryPlan(
                eventTypes: ['strike'],
                terms: ['strike'],
                dateFrom: '2026-06-05',
                dateTo: '2026-06-07',
            )
        );
        $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            '2026-06-05',
            'Netherlands',
            false,
            new SearchQueryPlan(
                eventTypes: ['strike'],
                terms: ['strike'],
                dateFrom: '2026-06-05',
            )
        );
        // Legacy structured date (no plan) and an undated call.
        $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);
        $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertCount(4, $requests);

        $range = $this->queryParams($requests[0]);
        $this->assertStringContainsString('Amsterdam Airport Schiphol', $range['q']);
        $this->assertSame('20', $range['count']);
        $this->assertSame('GB', $range['country']);
        $this->assertSame('en', $range['search_lang']);
        $this->assertSame('2026-06-05to2026-06-07', $range['freshness']);
        $this->assertTrue($requests[0]->hasHeader('X-Subscription-Token', 'test-key'));

        $singleDay = $this->queryParams($requests[1]);
        $this->assertSame('2026-06-05to2026-06-05', $singleDay['freshness']);

        $legacyDate = $this->queryParams($requests[2]);
        $this->assertSame('2026-05-14to2026-05-14', $legacyDate['freshness']);
        $this->assertSame('20', $legacyDate['count']);
        $this->assertSame('GB', $legacyDate['country']);
        $this->assertSame('en', $legacyDate['search_lang']);

        $undated = $this->queryParams($requests[3]);
        $this->assertArrayNotHasKey('freshness', $undated);

        $undatedPlan = $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            null,
            'Netherlands',
            false,
            new SearchQueryPlan(eventTypes: ['strike'], terms: ['strike'])
        );
        $this->assertSame([], $undatedPlan);
        $this->assertCount(5, $requests);
        $this->assertArrayNotHasKey('freshness', $this->queryParams($requests[4]));
    }

    public function test_brave_search_adapter_preserves_direct_url_domain_and_handles_missing_or_invalid_page_age(): void
    {
        Http::fake([
            'api.search.brave.com/*' => Http::response(['web' => ['results' => [
                [
                    'title' => 'Brave direct copy',
                    'url' => 'https://www.reuters.com/world/europe/ams-strike?utm_source=brave',
                    'description' => '<strong>Flights</strong> disrupted at AMS',
                    'page_age' => '2026-06-05T09:30:00Z',
                ],
                [
                    'title' => 'Undated Brave copy',
                    'url' => 'https://www.reuters.com/world/europe/ams-strike-undated',
                    'description' => 'More flights disrupted at AMS',
                ],
                [
                    'title' => 'Invalid date Brave copy',
                    'url' => 'https://example.com/story',
                    'description' => 'Another report about AMS',
                    'page_age' => 'not-a-date',
                ],
                ['title' => 'Missing URL'],
                'not-an-array',
                [
                    'title' => 'Non-http URL',
                    'url' => 'ftp://example.com/file',
                    'description' => 'Ignored',
                ],
            ]]], 200),
        ]);

        $engine = new BraveSearchEngine('test-key');
        $results = $engine->search('Amsterdam Airport Schiphol', 'AMS', null, 'Netherlands', false);

        $this->assertCount(3, $results);

        $first = $results[0];
        $this->assertSame('https://www.reuters.com/world/europe/ams-strike?utm_source=brave', $first['url']);
        $this->assertSame('www.reuters.com', $first['domain']);
        $this->assertSame('www.reuters.com', $first['source']);
        $this->assertSame('Flights disrupted at AMS', $first['snippet']);
        $this->assertSame('2026-06-05', $first['date']);
        $this->assertFalse($first['dateMissing']);
        $this->assertSame('Brave Search', $first['engine']);

        $this->assertNull($results[1]['date']);
        $this->assertTrue($results[1]['dateMissing']);

        // A malformed page_age is treated as missing, never as an invented date.
        $this->assertNull($results[2]['date']);
        $this->assertTrue($results[2]['dateMissing']);
    }

    public function test_brave_search_adapter_returns_empty_for_valid_empty_results(): void
    {
        Http::fake(['api.search.brave.com/*' => Http::response(['web' => ['results' => []]], 200)]);

        $results = (new BraveSearchEngine('test-key'))
            ->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame([], $results);
    }

    public function test_brave_search_adapter_reports_rate_limit_and_server_errors(): void
    {
        $statuses = [429, 500, 401];
        $index = 0;
        Http::fake(function () use (&$index, $statuses) {
            return Http::response(['error' => 'stub'], $statuses[$index++]);
        });

        try {
            (new BraveSearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected rate-limit error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Brave Search rate limit reached (HTTP 429).', $e->getMessage());
        }

        try {
            (new BraveSearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected server error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Brave Search returned HTTP 500.', $e->getMessage());
        }

        try {
            (new BraveSearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected auth error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Brave Search request was rejected (HTTP 401); check BRAVE_SEARCH_API_KEY.', $e->getMessage());
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }
    }

    public function test_brave_search_adapter_reports_timeout(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 10000 milliseconds');
        });

        try {
            (new BraveSearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected timeout error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Brave Search request failed', $e->getMessage());
            $this->assertStringContainsString('timed out', $e->getMessage());
        }
    }

    public function test_brave_search_adapter_rejects_malformed_responses(): void
    {
        $cases = [
            'non-json' => fn () => Http::response('<html>bad gateway</html>', 200),
            'missing web results' => fn () => Http::response(['unexpected' => 'payload'], 200),
            'web results wrong type' => fn () => Http::response(['web' => ['results' => 'oops']], 200),
            'empty object' => fn () => Http::response('{}', 200),
        ];

        $index = 0;
        $stubs = array_values($cases);
        Http::fake(function () use (&$index, $stubs) {
            return $stubs[$index++]();
        });

        foreach (array_keys($cases) as $label) {
            try {
                (new BraveSearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
                $this->fail("Expected malformed response error for {$label}");
            } catch (\RuntimeException $e) {
                $this->assertSame('Unexpected Brave Search response', $e->getMessage(), $label);
            }
        }

        $this->assertSame(count($cases), $index);
    }

    public function test_brave_search_adapter_never_claims_or_runs_country_scope_probe(): void
    {
        Http::fake(['api.search.brave.com/*' => Http::response(['web' => ['results' => [[
            'title' => 'Heathrow Airport strike disruption hits travel',
            'url' => 'https://www.reuters.com/brave-1',
            'description' => 'Flights at LHR disrupted amid strike action',
            'page_age' => '2026-05-14T09:00:00Z',
        ]]]], 200)]);

        $plan = new SearchQueryPlan(
            eventTypes: ['strike'],
            terms: ['strike'],
            dateFrom: '2026-05-14',
            probeCountryName: 'Netherlands',
        );
        $results = (new BraveSearchEngine('test-key'))
            ->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false, $plan);

        $this->assertCount(1, $results);
        $this->assertArrayNotHasKey('scopeProbe', $results[0]);
        Http::assertSentCount(1);
        Http::assertSent(
            fn (Request $request) => ! str_contains(urldecode($request->url()), 'Netherlands airports')
        );
    }

    public function test_tavily_search_adapter_returns_normalized_results(): void
    {
        Http::fake([
            'api.tavily.com/*' => Http::response([
                'results' => [
                    [
                        'title' => 'Heathrow Airport strike disruption hits travel',
                        'url' => 'https://www.reuters.com/tavily-1',
                        'content' => 'Flights at LHR disrupted amid strike action',
                        'published_date' => '2026-05-14T09:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        $engine = new TavilySearchEngine('test-key');
        $results = $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame('Tavily', $engine->getName());
        $this->assertCount(1, $results);
        $this->assertSame('www.reuters.com', $results[0]['domain']);
        $this->assertSame('2026-05-14', $results[0]['date']);
    }

    public function test_tavily_search_adapter_uses_created_at_as_fallback_date(): void
    {
        Http::fake([
            'api.tavily.com/*' => Http::response([
                'results' => [
                    [
                        'title' => 'Heathrow strike update',
                        'url' => 'https://www.bbc.co.uk/tavily-1',
                        'content' => 'Strike update',
                        'created_at' => '2026-05-14T12:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        $engine = new TavilySearchEngine('test-key');
        $results = $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);

        $this->assertSame('2026-05-14', $results[0]['date']);
    }

    public function test_tavily_search_adapter_sends_freshness_and_sensible_defaults(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['results' => []], 200);
        });

        $engine = new TavilySearchEngine('test-key');
        $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            '2026-06-05',
            'Netherlands',
            false,
            new SearchQueryPlan(
                eventTypes: ['strike'],
                terms: ['strike'],
                dateFrom: '2026-06-05',
                dateTo: '2026-06-07',
            )
        );
        $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            '2026-06-05',
            'Netherlands',
            false,
            new SearchQueryPlan(
                eventTypes: ['strike'],
                terms: ['strike'],
                dateFrom: '2026-06-05',
            )
        );
        // Legacy structured date (no plan) and an undated call.
        $engine->search('Heathrow Airport', 'LHR', '2026-05-14', 'United Kingdom', false);
        $engine->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertCount(4, $requests);

        $body = $requests[0]->data();
        $this->assertStringContainsString('Amsterdam Airport Schiphol', $body['query'] ?? '');
        $this->assertSame('general', $body['topic'] ?? null);
        $this->assertTrue($body['include_published_date'] ?? false);
        $this->assertFalse($body['filter_by_published_date'] ?? true);
        $this->assertSame('2026-06-05', $body['start_date'] ?? null);
        $this->assertSame('2026-06-07', $body['end_date'] ?? null);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer test-key'));

        $singleDayBody = $requests[1]->data();
        $this->assertSame('2026-06-05', $singleDayBody['start_date'] ?? null);
        $this->assertSame('2026-06-05', $singleDayBody['end_date'] ?? null);

        $legacyBody = $requests[2]->data();
        $this->assertSame('2026-05-14', $legacyBody['start_date'] ?? null);
        $this->assertSame('2026-05-14', $legacyBody['end_date'] ?? null);

        $undatedBody = $requests[3]->data();
        $this->assertArrayNotHasKey('start_date', $undatedBody);
        $this->assertArrayNotHasKey('end_date', $undatedBody);
    }

    public function test_tavily_search_adapter_preserves_direct_url_domain_and_handles_missing_dates(): void
    {
        Http::fake([
            'api.tavily.com/*' => Http::response(['results' => [
                [
                    'title' => 'Tavily direct copy',
                    'url' => 'https://www.reuters.com/world/europe/ams-strike?utm_source=tavily',
                    'content' => 'Flights disrupted at AMS',
                    'published_date' => '2026-06-05T09:30:00Z',
                ],
                [
                    'title' => 'Undated Tavily copy',
                    'url' => 'https://www.reuters.com/world/europe/ams-strike-undated',
                    'content' => 'More flights disrupted at AMS',
                ],
                [
                    'title' => 'Invalid date Tavily copy',
                    'url' => 'https://example.com/story',
                    'content' => 'Another report about AMS',
                    'published_date' => 'not-a-date',
                ],
                ['title' => 'Missing URL'],
                'not-an-array',
                [
                    'title' => 'Non-http URL',
                    'url' => 'ftp://example.com/file',
                    'content' => 'Ignored',
                ],
            ]], 200),
        ]);

        $engine = new TavilySearchEngine('test-key');
        $results = $engine->search('Amsterdam Airport Schiphol', 'AMS', null, 'Netherlands', false);

        // Items 1, 2, 3 have valid URLs (http/https) and pass validation
        // Item 4 is missing URL, items 5 is not-array, item 6 has non-http URL
        $this->assertCount(3, $results);

        $first = $results[0];
        $this->assertSame('https://www.reuters.com/world/europe/ams-strike?utm_source=tavily', $first['url']);
        $this->assertSame('www.reuters.com', $first['domain']);
        $this->assertSame('Flights disrupted at AMS', $first['snippet']);
        $this->assertSame('2026-06-05', $first['date']);
        $this->assertFalse($first['dateMissing']);
        $this->assertSame('Tavily', $first['engine']);

        $this->assertNull($results[1]['date']);
        $this->assertTrue($results[1]['dateMissing']);

        $this->assertNull($results[2]['date']);
        $this->assertTrue($results[2]['dateMissing']);
    }

    public function test_tavily_search_adapter_returns_empty_for_valid_empty_results(): void
    {
        Http::fake(['api.tavily.com/*' => Http::response(['results' => []], 200)]);

        $results = (new TavilySearchEngine('test-key'))
            ->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);

        $this->assertSame([], $results);
    }

    public function test_tavily_search_adapter_reports_rate_limit_and_server_errors(): void
    {
        $statuses = [429, 500, 401];
        $index = 0;
        Http::fake(function () use (&$index, $statuses) {
            return Http::response(['error' => 'stub'], $statuses[$index++]);
        });

        try {
            (new TavilySearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected rate-limit error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Tavily rate limit reached (HTTP 429).', $e->getMessage());
        }

        try {
            (new TavilySearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected server error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Tavily returned HTTP 500.', $e->getMessage());
        }

        try {
            (new TavilySearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
            $this->fail('Expected auth error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Tavily request was rejected (HTTP 401); check TAVILY_API_KEY.', $e->getMessage());
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }
    }

    public function test_tavily_search_adapter_rejects_malformed_responses(): void
    {
        $cases = [
            'non-json' => fn () => Http::response('<html>bad gateway</html>', 200),
            'missing results' => fn () => Http::response(['unexpected' => 'payload'], 200),
            'results wrong type' => fn () => Http::response(['results' => 'oops'], 200),
            'empty object' => fn () => Http::response('{}', 200),
        ];

        $index = 0;
        $stubs = array_values($cases);
        Http::fake(function () use (&$index, $stubs) {
            return $stubs[$index++]();
        });

        foreach (array_keys($cases) as $label) {
            try {
                (new TavilySearchEngine('test-key'))->search('Heathrow Airport', 'LHR', null, 'United Kingdom', false);
                $this->fail("Expected malformed response error for {$label}");
            } catch (\RuntimeException $e) {
                $this->assertSame('Unexpected Tavily response', $e->getMessage(), $label);
            }
        }

        $this->assertSame(count($cases), $index);
    }

    public function test_tavily_results_are_saveable_not_display_only(): void
    {
        Http::fake([
            'api.tavily.com/*' => Http::response([
                'results' => [
                    [
                        'title' => 'Tavily saveable result',
                        'url' => 'https://www.reuters.com/tavily-saveable',
                        'content' => 'Saveable content',
                        'published_date' => '2026-06-05T09:00:00Z',
                    ],
                ],
            ], 200),
        ]);

        $engine = new TavilySearchEngine('test-key');
        $results = $engine->search('Heathrow Airport', 'LHR', '2026-06-05', 'United Kingdom', false);

        $this->assertCount(1, $results);
        $this->assertFalse($results[0]['dateMissing']);
        // Tavily results are saveable (no displayOnly flag from the engine)
        // The engine itself doesn't tag displayOnly; that happens in LiveSearchService
        $this->assertSame('Tavily', $results[0]['engine']);
    }

    public function test_tavily_date_params_use_start_date_end_date_format(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::response(['results' => []], 200);
        });

        $engine = new TavilySearchEngine('test-key');
        $engine->search(
            'Amsterdam Airport Schiphol',
            'AMS',
            '2026-06-05',
            'Netherlands',
            false,
            new SearchQueryPlan(
                eventTypes: ['strike'],
                terms: ['strike'],
                dateFrom: '2026-06-05',
                dateTo: '2026-06-07',
            )
        );

        $this->assertCount(1, $requests);
        $body = $requests[0]->data();
        $this->assertArrayHasKey('start_date', $body);
        $this->assertArrayHasKey('end_date', $body);
        $this->assertSame('2026-06-05', $body['start_date']);
        $this->assertSame('2026-06-07', $body['end_date']);
        $this->assertArrayNotHasKey('tavily_date_range', $body);
    }
}
