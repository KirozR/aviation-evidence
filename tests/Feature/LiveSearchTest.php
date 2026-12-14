<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The local .env enables a real SearXNG instance; tests must opt in
        // explicitly (the dedicated SearXNG test sets its own URL).
        config(['services.searxng.url' => null]);
    }

    private function fakeEngines(): void
    {
        $googleRss = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://www.reuters.com/news-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action nationwide across UK airports, also FRA Frankfurt Airport disrupted</description>
          </item>
          <item>
            <title>Ground stops issued at all main airports across the DMV for stormy weather</title>
            <link>https://wjla.com/news/local/ground-stops-dmv</link>
            <pubDate>Tue, 28 Jul 2026 18:00:00 GMT</pubDate>
            <source url="https://wjla.com">WJLA</source>
            <description>Ground stops issued at all main airports across the DMV for stormy weather</description>
          </item>
        </channel></rss>
        XML;

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
        ]);
    }

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => $email,
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    public function test_live_search_merges_engines_and_analyses_scope(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Country::create(['name' => 'Germany', 'code' => 'DE']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $fra = Country::where('code', 'DE')->first();
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Main Airport', 'country_id' => $fra->id]);
        CourtDecision::create([
            'case_name' => 'Test Strike Judgment',
            'citation' => '[2026] TEST 1',
            'court' => 'Test Court',
            'jurisdiction' => 'UK261',
            'decision_date' => '2026-01-01',
            'principle' => 'Strikes by the carrier\'s own staff are not extraordinary circumstances.',
            'is_verified' => true,
        ]);

        $this->fakeEngines();
        $user = $this->makeUser('tester@example.com');

        $response = $this->actingAs($user)->get('/search/live?airport=LHR&date=2026-05-14');

        $response->assertOk();
        $response->assertSee('Live Event Search');
        $response->assertSee('Analytical Report');
        $response->assertSee('Same-country airports checked');
        $response->assertSee('Heathrow Airport strike disruption hits travel');
        $response->assertSee('FRA');
        $response->assertSee('nationwide');
        $response->assertSee('Test Strike Judgment');
        $response->assertSee('Filtered out');
        $response->assertSee('Reputable');
        $response->assertDontSee('Wikipedia');
        $response->assertDontSee('Sources that could not be searched');
        $response->assertSee('14/05/2026');

        // Second request is served from the cache: the cached payload must
        // render identically (plain arrays only, no Eloquent objects).
        $this->actingAs($user)
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Analytical Report')
            ->assertSee('FRA');
    }

    public function test_local_news_ground_stop_article_kept_for_iad(): void
    {
        $country = Country::create(['name' => 'United States', 'code' => 'US']);
        Airport::create(['iata_code' => 'IAD', 'name' => 'Washington Dulles International Airport', 'city' => 'Dulles', 'country_id' => $country->id]);
        $this->fakeEngines();

        $this->actingAs($this->makeUser('tester-usa@example.com'))
            ->get('/search/live?airport=IAD&date=2026-07-28')
            ->assertOk()
            ->assertSee('Ground stops issued at all main airports across the DMV for stormy weather')
            ->assertSee('Local news')
            ->assertSee('Analytical Report')
            ->assertDontSee('Heathrow Airport strike disruption hits travel');
    }

    public function test_live_search_accepts_european_date_format(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $this->fakeEngines();

        $this->actingAs($this->makeUser('tester2@example.com'))
            ->get('/search/live?airport=LHR&date=14/05/2026')
            ->assertOk()
            ->assertSee('14/05/2026')
            ->assertSee('Analytical Report');
    }

    public function test_live_search_rejects_invalid_european_date(): void
    {
        $this->actingAs($this->makeUser('tester3@example.com'))
            ->get('/search/live?airport=LHR&date=32/13/2026')
            ->assertOk()
            ->assertSee('DD/MM/YYYY')
            ->assertDontSee('Analytical Report');
    }

    public function test_live_search_form_shows_without_airport(): void
    {
        $user = User::create([
            'name' => 'Tester',
            'email' => 'tester4@example.com',
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/search/live')
            ->assertOk()
            ->assertSee('Live Event Search')
            ->assertSee('DD/MM/YYYY');
    }

    public function test_live_result_can_be_saved_to_eoc_database(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $airport = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $user = $this->makeUser('saver@example.com');

        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Ground stops issued at Heathrow Airport for stormy weather',
            'url' => 'https://www.reuters.com/save-test-1',
            'source' => 'Reuters',
            'tier_label' => 'Reputable',
            'date' => '2026-07-28',
            'snippet' => 'Flights halted at Heathrow Airport amid severe storms',
        ];

        $this->actingAs($user)
            ->post('/search/live/save', $payload)
            ->assertRedirect(route('search.live', ['airport' => 'LHR', 'date' => '28/07/2026']));

        $this->assertDatabaseHas('eoc_events', [
            'source_url' => 'https://www.reuters.com/save-test-1',
            'airport_id' => $airport->id,
            'event_type' => 'airport_closure',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);

        // Saving the same source again does not duplicate the event.
        $this->actingAs($user)->post('/search/live/save', $payload);
        $this->assertDatabaseCount('eoc_events', 1);

        // The confirmed publisher is learned as a trusted domain.
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'reuters.com', 'tier' => 'Reputable']);
    }

    public function test_domain_learned_from_imports_is_trusted_in_live_search(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        \App\Models\TrustedDomain::create(['domain' => 'learnednews.example', 'tier' => 'Local news']);

        $googleRss = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://learnednews.example/story-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://learnednews.example">Learned News</source>
            <description>Flights at LHR disrupted amid strike action at Heathrow Airport</description>
          </item>
        </channel></rss>
        XML;

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
        ]);

        $this->actingAs($this->makeUser('learned@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertSee('Local news');
    }

    public function test_country_wide_search_keeps_country_results_and_rejects_other_countries(): void
    {
        $de = Country::create(['name' => 'Germany', 'code' => 'DE']);
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Main Airport', 'country_id' => $de->id]);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);

        $googleRss = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Germany airports strike disruption hits flights</title>
            <link>https://www.reuters.com/de-strike-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights cancelled across Germany airports amid ATC strike, FRA Frankfurt Airport affected</description>
          </item>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://www.reuters.com/gb-strike-1</link>
            <pubDate>Thu, 14 May 2026 10:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action at Heathrow Airport</description>
          </item>
        </channel></rss>
        XML;

        Http::fake(['news.google.com/*' => Http::response($googleRss, 200)]);

        $this->actingAs($this->makeUser('country@example.com'))
            ->get('/search/live?country=DE&date=2026-05-14')
            ->assertOk()
            ->assertSee('country-wide search: Germany')
            ->assertSee('Germany airports strike disruption hits flights')
            ->assertDontSee('Heathrow Airport strike disruption hits travel');
    }

    public function test_searxng_engine_used_when_configured_and_wikipedia_excluded(): void
    {
        config(['services.searxng.url' => 'http://searxng.test']);

        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $emptyRss = '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>';
        Http::fake([
            'searxng.test/*' => Http::response(['results' => [
                [
                    'title' => 'Heathrow Airport strike disruption hits travel',
                    'url' => 'https://www.reuters.com/searx-1',
                    'content' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
                    'publishedDate' => '2026-05-14T09:00:00Z',
                    'engine' => 'google news',
                ],
                [
                    'title' => 'Heathrow Airport strike encyclopedia entry',
                    'url' => 'https://en.wikipedia.org/wiki/Heathrow_Airport_strike',
                    'content' => 'Flights cancelled at Heathrow Airport following strike action',
                    'publishedDate' => '2026-05-14T09:00:00Z',
                    'engine' => 'wikipedia',
                ],
            ]], 200),
            'news.google.com/*' => Http::response($emptyRss, 200),
        ]);

        $this->actingAs($this->makeUser('searxng@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertSee('SearXNG')
            ->assertDontSee('Heathrow Airport strike encyclopedia entry');
    }

    public function test_google_search_engine_used_when_configured(): void
    {
        config([
            'services.google_search.key' => 'test-google-key',
            'services.google_search.cx' => 'test-cx',
        ]);

        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $emptyRss = '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>';
        Http::fake([
            'www.googleapis.com/customsearch/v1*' => Http::response(['items' => [
                [
                    'title' => 'Heathrow Airport strike disruption hits travel',
                    'link' => 'https://www.reuters.com/google-1',
                    'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
                ],
            ]], 200),
            'news.google.com/*' => Http::response($emptyRss, 200),
        ]);

        $this->actingAs($this->makeUser('googlesearch@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertSee('Google Search');
    }

    public function test_brave_search_engine_used_when_configured(): void
    {
        config(['services.brave_search.key' => 'test-brave-key']);

        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $emptyRss = '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>';
        Http::fake([
            'api.search.brave.com/res/v1/web/search*' => Http::response(['web' => ['results' => [
                [
                    'title' => 'Heathrow Airport strike disruption hits travel',
                    'url' => 'https://www.reuters.com/brave-1',
                    'description' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
                    'page_age' => '2026-05-14T09:00:00Z',
                ],
            ]]], 200),
            'news.google.com/*' => Http::response($emptyRss, 200),
        ]);

        $this->actingAs($this->makeUser('brave@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertSee('Brave Search');
    }

    public function test_unverified_source_is_kept_when_location_date_and_circumstances_match(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $googleRss = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Unknown publisher reports Heathrow Airport strike disruption</title>
            <link>https://unknown-travel-news.example.com/lhr-strike</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://unknown-travel-news.example.com">Unknown Travel News</source>
            <description>Flights at LHR cancelled and delayed amid a Heathrow Airport staff strike on 14 May 2026</description>
          </item>
        </channel></rss>
        XML;

        Http::fake(['news.google.com/*' => Http::response($googleRss, 200)]);

        $this->actingAs($this->makeUser('unverified@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Potential unverified sources')
            ->assertSee('Unknown publisher reports Heathrow Airport strike disruption')
            ->assertSee('Unverified')
            ->assertSee('Add as Unverified Lead');
    }
}
