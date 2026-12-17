<?php

namespace Tests\Feature;

use App\Services\Search\Engines\BraveSearchEngine;
use App\Services\Search\Engines\GoogleNewsRssEngine;
use App\Services\Search\Engines\GoogleProgrammableSearchEngine;
use App\Services\Search\Engines\SearXngEngine;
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
    }
}
