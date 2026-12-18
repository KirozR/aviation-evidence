<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\User;
use App\Services\Search\DisplayOnlySources;
use App\Services\Search\Engines\SearchEngineInterface;
use App\Services\Search\LiveSearchService;
use App\Services\Search\SearchQueryPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchEngineSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.searxng.url' => null,
            'services.google_search.key' => '',
            'services.google_search.cx' => '',
            'services.brave_search.key' => '',
            'services.tavily.key' => '',
            'services.live_search.ai_analysis' => false,
            'services.live_search.search_budget_seconds' => 15,
            'services.nvidia_ai_enabled' => false,
        ]);

        Http::preventStrayRequests();
    }

    private function makeUser(string $email = 'engine-safety@example.com'): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => $email,
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);
    }

    private function makeLhr(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create([
            'iata_code' => 'LHR',
            'name' => 'London Heathrow Airport',
            'city' => 'London',
            'country_id' => $country->id,
        ]);
    }

    private function googleRss(): string
    {
        return <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://news.google.com/rss/articles/google-lhr-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action at Heathrow Airport.</description>
          </item>
        </channel></rss>
        XML;
    }

    private function googleRssForJune(): string
    {
        return <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>LHR Airport strike coverage on June 5</title>
            <link>https://news.google.com/rss/articles/google-lhr-june-5</link>
            <pubDate>Thu, 05 Jun 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted on June 5 amid strike action.</description>
          </item>
        </channel></rss>
        XML;
    }

    private function braveResults(): array
    {
        return ['web' => ['results' => [[
            'title' => 'Heathrow Airport strike: Brave exclusive update',
            'url' => 'https://www.reuters.com/brave-exclusive-lhr',
            'description' => 'Flights at LHR disrupted amid strike action at Heathrow Airport.',
            'page_age' => '2026-05-14T10:00:00Z',
        ]]]];
    }

    private function braveResultsJune(): array
    {
        return ['web' => ['results' => [[
            'title' => 'LHR Airport June 5 strike: Brave exclusive',
            'url' => 'https://www.reuters.com/brave-lhr-june-5',
            'description' => 'Flights at LHR disrupted on June 5 amid strike action.',
            'page_age' => '2026-06-05T10:00:00Z',
        ]]]];
    }

    public function test_enabling_an_optional_engine_does_not_reuse_single_engine_cache(): void
    {
        $this->makeLhr();
        Http::fake([
            'news.google.com/*' => Http::response($this->googleRss(), 200),
            'api.search.brave.com/*' => Http::response($this->braveResults(), 200),
        ]);

        $user = $this->makeUser();
        $url = '/search/live?airport=LHR&date=2026-05-14';

        $googleOnly = $this->actingAs($user)->get($url);
        $googleOnly->assertOk();
        $googleOnly->assertSee('Heathrow Airport strike disruption hits travel');
        $googleOnly->assertDontSee('Heathrow Airport strike: Brave exclusive update');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.search.brave.com'));

        // Enabling Brave changes the enabled-engine signature in the cache
        // key; the cached Google-only payload must not be served again.
        config(['services.brave_search.key' => 'test-brave-key']);

        $withBrave = $this->actingAs($user)->get($url);
        $withBrave->assertOk();
        $withBrave->assertSee('Heathrow Airport strike disruption hits travel');
        $withBrave->assertSee('Heathrow Airport strike: Brave exclusive update');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.search.brave.com'));
    }

    public function test_optional_engine_failure_is_recorded_honestly_and_report_still_renders(): void
    {
        $nl = Country::create(['name' => 'Netherlands', 'code' => 'NL']);
        Airport::create([
            'iata_code' => 'AMS',
            'name' => 'Amsterdam Airport Schiphol',
            'city' => 'Amsterdam',
            'country_id' => $nl->id,
        ]);

        $rss = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Amsterdam Schiphol Airport strike disrupts flights</title>
            <link>https://news.google.com/rss/articles/ams-strike-1</link>
            <pubDate>Fri, 05 Jun 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.</description>
          </item>
        </channel></rss>
        XML;

        config(['services.brave_search.key' => 'test-brave-key']);
        Http::fake([
            'news.google.com/*' => Http::response($rss, 200),
            'api.search.brave.com/*' => Http::response('upstream error', 500),
        ]);

        $user = $this->makeUser('engine-error@example.com');
        $response = $this->actingAs($user)->get('/search/live?q='.urlencode('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Amsterdam Schiphol Airport strike disrupts flights');
        $response->assertSee('Sources that could not be searched (1)');

        $result = $response->viewData('result');
        $this->assertArrayHasKey('Brave Search', $result['engineErrors']);
        $this->assertNotNull($result['report']);
        $this->assertTrue(
            collect($result['report']['gaps'])->contains(
                fn ($gap) => str_contains((string) $gap, 'Some engines could not be searched: Brave Search')
            ),
            'The deterministic report gaps must name the failed engine.'
        );

        // Legacy structured view shows the same honest engine error panel.
        $legacy = $this->actingAs($user)->get('/search/live?airport=AMS&date=2026-06-05');
        $legacy->assertOk();
        $legacy->assertSee('Sources that could not be searched (1)');
        $legacy->assertSee('Brave Search');
    }

    public function test_hard_deadline_skips_a_later_engine_instead_of_exceeding_budget(): void
    {
        $this->makeLhr();
        config(['services.live_search.search_budget_seconds' => 3]);

        $slow = new class implements SearchEngineInterface
        {
            public function search(
                string $corePhrase,
                string $code,
                ?string $date,
                ?string $countryName,
                bool $countryMode,
                ?SearchQueryPlan $plan = null,
                ?int $timeoutSeconds = null
            ): array {
                usleep(1_200_000);

                return [];
            }

            public function getName(): string
            {
                return 'Slow Engine';
            }
        };

        $later = new class implements SearchEngineInterface
        {
            public bool $called = false;

            public function search(
                string $corePhrase,
                string $code,
                ?string $date,
                ?string $countryName,
                bool $countryMode,
                ?SearchQueryPlan $plan = null,
                ?int $timeoutSeconds = null
            ): array {
                $this->called = true;

                return [];
            }

            public function getName(): string
            {
                return 'Later Engine';
            }
        };

        $service = new LiveSearchService(engines: [$slow, $later]);
        $startedAt = microtime(true);
        $payload = $service->search('LHR', '2026-05-14');
        $elapsed = microtime(true) - $startedAt;

        $this->assertFalse($later->called);
        $this->assertArrayHasKey('Later Engine', $payload['engineErrors']);
        $this->assertStringContainsString('Skipped: 3s live-search deadline reached', $payload['engineErrors']['Later Engine']);
        $this->assertArrayNotHasKey('Slow Engine', $payload['engineErrors']);
        $this->assertLessThan(3.0, $elapsed);
    }

    public function test_brave_result_is_tagged_display_only_and_cannot_be_saved_via_quick_save(): void
    {
        $this->makeLhr();
        config(['services.brave_search.key' => 'test-brave-key']);

        $brave = $this->braveResults();
        Http::fake([
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $user = $this->makeUser();
        $response = $this->actingAs($user)->get('/search/live?airport=LHR&date=2026-05-14');

        $response->assertOk();
        $response->assertSee('Brave result — display only, cannot save as EoC yet.');
        $response->assertSee('Heathrow Airport strike: Brave exclusive update');

        // The save form should not appear for display-only results
        $response->assertDontSee('Add to EoC Database');
    }

    public function test_brave_save_via_quick_save_returns_rejection_notice(): void
    {
        $this->makeLhr();
        config(['services.brave_search.key' => 'test-brave-key']);

        $brave = $this->braveResults();
        Http::fake([
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $user = $this->makeUser();
        $response = $this->actingAs($user)->get('/search/live?airport=LHR&date=2026-05-14');

        $response->assertOk();

        // Try to save via quick-save endpoint (POST to /search/live/save)
        // The form data should be rejected because engine is Brave Search
        $saveResponse = $this->actingAs($user)->post('/search/live/save', [
            'airport_code' => 'LHR',
            'title' => 'Test title',
            'url' => 'https://www.reuters.com/brave-exclusive-lhr',
            'date' => '2026-05-14',
            'engine' => 'Brave Search',
        ]);

        // Redirect preserves context (airport, date, etc.) with error notice flashed
        $saveResponse->assertRedirect(
            route('search.live', ['airport' => 'LHR', 'date' => '2026-05-14'])
        );
        $saveResponse->assertSessionHas('error', DisplayOnlySources::BraveSaveRejection);
    }

    public function test_brave_source_in_report_approval_is_rejected(): void
    {
        $this->makeLhr();
        config([
            'services.brave_search.key' => 'test-brave-key',
            'services.live_search.ai_analysis' => false,
        ]);

        $brave = $this->braveResultsJune();
        Http::fake([
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $user = $this->makeUser();
        $response = $this->actingAs($user)->get('/search/live?q='.urlencode('Did LHR airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $result = $response->viewData('result');

        // Verify the Brave result is in the report with displayOnly=true
        $report = $result['report'];
        $braveSource = collect($report['sources'] ?? [])->firstWhere('engine', 'Brave Search');
        $this->assertNotNull($braveSource, 'Brave Search result should be in the report');
        $this->assertTrue($braveSource['displayOnly'] ?? false, 'Brave Search result must be tagged as displayOnly');

        // Try to approve the Brave source via report token
        $token = $result['report_token'];
        $approveResponse = $this->actingAs($user)->post('/search/live/approve', [
            'report_token' => $token,
            'reviewed' => '1',
            'dates_confirmed' => 'accepted',
            'source_url' => $braveSource['url'],
            'event_type' => 'airline_strike',
            'description' => 'Test description',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
            'scope' => 'airport',
            'airports' => ['LHR'],
        ]);

        $approveResponse->assertSessionHasErrors('source_url');
        // The Brave rejection message is in the validation errors for source_url
        $errors = $approveResponse->getSession()->get('errors') ?? $approveResponse->getSession()->get('old_errors') ?? [];
        $sourceUrlErrors = $errors->get('source_url', []);
        $this->assertContains(DisplayOnlySources::BraveSaveRejection, $sourceUrlErrors,
            'Brave rejection message should be in source_url validation errors');

        // No EoC event should be created
        $this->assertDatabaseCount('eoc_events', 0);
    }

    public function test_mixed_google_news_and_brave_results_only_google_is_saveable(): void
    {
        $this->makeLhr();
        config(['services.brave_search.key' => 'test-brave-key']);

        $googleRss = $this->googleRssForJune();
        $brave = $this->braveResultsJune();
        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $user = $this->makeUser();
        $response = $this->actingAs($user)->get('/search/live?q='.urlencode('Did LHR airport have a strike on 5 June 2026?'));

        $response->assertOk();

        $result = $response->viewData('result');
        $report = $result['report'];

        // Both Google News and Brave results should be in the report
        $googleSource = collect($report['sources'] ?? [])->firstWhere('engine', 'Google News');
        $braveSource = collect($report['sources'] ?? [])->firstWhere('engine', 'Brave Search');

        $this->assertNotNull($googleSource, 'Google News result should be in the report');
        $this->assertNotNull($braveSource, 'Brave Search result should be in the report');

        // Google News should be saveable, Brave should not
        $this->assertTrue($googleSource['saveable'] ?? false, 'Google News result must be saveable');
        $this->assertFalse($braveSource['saveable'] ?? true, 'Brave Search result must NOT be saveable');

        // Test approval of Google News source succeeds
        $token = $result['report_token'];
        $approveGoogle = $this->actingAs($user)->post('/search/live/approve', [
            'report_token' => $token,
            'reviewed' => '1',
            'dates_confirmed' => 'accepted',
            'source_url' => $googleSource['url'],
            'event_type' => 'airline_strike',
            'description' => 'Test with Google News source',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
            'scope' => 'airport',
            'airports' => ['LHR'],
        ]);

        $approveGoogle->assertRedirect(route('search.live'));
        $approveGoogle->assertSessionHas('success');

        $this->assertDatabaseCount('eoc_events', 1);
    }
}
