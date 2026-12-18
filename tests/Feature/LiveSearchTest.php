<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use App\Models\User;
use Carbon\Carbon;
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

        // Live Search tests must never make real hosted calls. AI analysis
        // is opt-in and disabled by default; this guards that behaviour.
        Http::preventStrayRequests();
        config(['services.live_search.ai_analysis' => false]);

        // Clear optional engine keys to ensure tests run with predictable engine counts
        config(['services.tavily.key' => '']);
    }

    private function fakeEngines(): void
    {
        $googleRss = <<<'XML'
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
        TrustedDomain::create(['domain' => 'learnednews.example', 'tier' => 'Local news']);

        $googleRss = <<<'XML'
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

        $googleRss = <<<'XML'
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

        $googleRss = <<<'XML'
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

    public function test_live_search_rejects_malformed_airport_code_without_searching(): void
    {
        $this->actingAs($this->makeUser('bad-airport@example.com'))
            ->get('/search/live?airport=LH&date=14/05/2026')
            ->assertOk()
            ->assertSee('Enter a 3-letter airport code')
            ->assertDontSee('Analytical Report');
    }

    public function test_live_search_rejects_unknown_country_without_searching(): void
    {
        Country::create(['name' => 'United Kingdom', 'code' => 'GB']);

        $this->actingAs($this->makeUser('bad-country@example.com'))
            ->get('/search/live?country=ZZ&date=14/05/2026')
            ->assertOk()
            ->assertSee('Unknown country')
            ->assertDontSee('Analytical Report');
    }

    public function test_live_result_saved_without_tier_label_becomes_unverified_lead(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $airport = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $user = $this->makeUser('unverified-save@example.com');

        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Airline staff strike halts flights at Heathrow Airport',
            'url' => 'https://unknown-news.example/strike-1',
            'source' => 'Unknown News',
            'date' => '2026-05-14',
            'snippet' => 'Flights cancelled amid a Heathrow Airport staff strike',
        ];

        $this->actingAs($user)
            ->post('/search/live/save', $payload)
            ->assertRedirect(route('search.live', ['airport' => 'LHR', 'date' => '14/05/2026']));

        $this->assertDatabaseHas('eoc_events', [
            'source_url' => 'https://unknown-news.example/strike-1',
            'airport_id' => $airport->id,
            'event_type' => 'airline_strike',
            'grade' => 'unverified_lead',
        ]);

        // An unverified lead is not a verified record.
        $event = EocEvent::where('source_url', 'https://unknown-news.example/strike-1')->firstOrFail();
        $this->assertFalse($event->is_verified);

        // No tier label was confirmed, so the publisher is not learned as trusted.
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'unknown-news.example']);
    }

    public function test_tampered_tier_label_cannot_upgrade_unknown_source(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $user = $this->makeUser('tampered@example.com');

        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Airline staff strike halts flights at Heathrow Airport',
            'url' => 'https://unknown-news.example/strike-official',
            'domain' => 'www.reuters.com',
            'source' => 'Unknown News',
            'tier_label' => 'Official',
            'date' => '2026-05-14',
            'snippet' => 'Flights cancelled amid a Heathrow Airport staff strike',
        ];

        $this->actingAs($user)->post('/search/live/save', $payload);

        $event = EocEvent::where('source_url', 'https://unknown-news.example/strike-official')->firstOrFail();
        $this->assertSame('unverified_lead', $event->grade);
        $this->assertFalse($event->is_verified);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'unknown-news.example']);
    }

    public function test_google_news_redirect_save_derives_tier_from_publisher_domain(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $user = $this->makeUser('google-redirect@example.com');

        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Heathrow Airport strike disruption hits travel',
            'url' => 'https://news.google.com/rss/articles/redirect-token-1',
            'domain' => 'www.reuters.com',
            'source' => 'Reuters',
            'tier_label' => 'Unverified',
            'date' => '2026-05-14',
            'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
        ];

        $this->actingAs($user)->post('/search/live/save', $payload);

        $event = EocEvent::where('source_url', 'https://news.google.com/rss/articles/redirect-token-1')->firstOrFail();
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'reuters.com', 'tier' => 'Reputable']);
    }

    public function test_live_result_saved_with_search_date_spans_article_and_search_dates(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $airport = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        $user = $this->makeUser('span-dates@example.com');

        // Flight/search date 2026-08-09, article published 2026-08-11
        // (follow-up coverage). The saved event must cover the flight
        // date so the claim EOC checker can match it.
        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Severe weather triggers wave of flight delays at Heathrow Airport',
            'url' => 'https://www.reuters.com/span-test-1',
            'source' => 'Reuters',
            'tier_label' => 'Reputable',
            'date' => '2026-08-11',
            'search_date' => '2026-08-09',
            'snippet' => 'Flights delayed amid severe storms at Heathrow Airport',
        ];

        $this->actingAs($user)
            ->post('/search/live/save', $payload)
            ->assertRedirect(route('search.live', ['airport' => 'LHR', 'date' => '11/08/2026']));

        $event = EocEvent::where('source_url', 'https://www.reuters.com/span-test-1')->firstOrFail();
        $this->assertSame('2026-08-09', substr((string) $event->start_date, 0, 10));
        $this->assertSame('2026-08-11', substr((string) $event->end_date, 0, 10));
        $this->assertSame($airport->id, $event->airport_id);
    }

    public function test_claim_live_search_shows_results_for_departure_and_arrival_airports(): void
    {
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $de = Country::create(['name' => 'Germany', 'code' => 'DE']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Main Airport', 'country_id' => $de->id]);

        $claim = Claim::create([
            'internal_id' => 'CLM-BOTH-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
            'refusal_reason' => 'Strike action.',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'LH123',
            'airline_name' => 'Lufthansa',
            'dep_airport' => 'LHR',
            'arr_airport' => 'FRA',
            'dep_date' => '2026-05-14',
        ]);

        $googleRss = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://www.reuters.com/both-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action at Heathrow Airport, also FRA Frankfurt Airport disrupted</description>
          </item>
        </channel></rss>
        XML;

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'disruption_cause' => ['type' => 'choice', 'choice' => 'strike', 'confidence' => 0.9],
                    'affected_airlines' => ['type' => 'choice', 'choice' => 'single', 'confidence' => 0.9],
                    'affected_airports' => ['type' => 'noul', 'noul' => 0.5],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 3],
            ], 200),
        ]);

        $this->actingAs($this->makeUser('both-airports@example.com'))
            ->get(route('claims.live-search', $claim))
            ->assertOk()
            ->assertSee('Leg 1 departure: LHR')
            ->assertSee('Leg 1 arrival: FRA')
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertSee('Add to EoC Database');
    }

    public function test_live_search_makes_no_ai_request_by_default(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $this->fakeEngines();

        $this->actingAs($this->makeUser('no-ai@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'integrate.api.nvidia.com'));
    }

    public function test_dated_airport_search_drops_wrong_city_only_result(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $googleRss = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Manchester Airport chaos: 40+ flights cancelled as UK travel disruption hits</title>
            <link>https://www.manchestereveningnews.co.uk/man-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.manchestereveningnews.co.uk">Manchester Evening News</source>
            <description>More than 40 flights cancelled amid UK travel disruption at Manchester Airport</description>
          </item>
        </channel></rss>
        XML;

        Http::fake(['news.google.com/*' => Http::response($googleRss, 200)]);

        $this->actingAs($this->makeUser('wrong-city@example.com'))
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Analytical Report')
            ->assertDontSee('Manchester Airport chaos');
    }

    public function test_undated_search_drops_old_articles_and_keeps_recent(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $recentPub = Carbon::now()->subDays(10)->format('D, d M Y H:i:s');
        $oldPub = Carbon::now()->subDays(400)->format('D, d M Y H:i:s');

        $googleRss = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<rss version="2.0"><channel>'
            .'<item>'
            .'<title>Heathrow Airport strike disruption hits travel</title>'
            .'<link>https://www.reuters.com/recent-1</link>'
            .'<pubDate>'.$recentPub.' GMT</pubDate>'
            .'<source url="https://www.reuters.com">Reuters</source>'
            .'<description>Flights at LHR disrupted amid strike action at Heathrow Airport</description>'
            .'</item>'
            .'<item>'
            .'<title>Heathrow Airport security strike chaos in 2025</title>'
            .'<link>https://www.reuters.com/old-1</link>'
            .'<pubDate>'.$oldPub.' GMT</pubDate>'
            .'<source url="https://www.reuters.com">Reuters</source>'
            .'<description>Flights at LHR cancelled amid Heathrow Airport security strike action</description>'
            .'</item>'
            .'</channel></rss>';

        Http::fake(['news.google.com/*' => Http::response($googleRss, 200)]);

        $this->actingAs($this->makeUser('undated-recency@example.com'))
            ->get('/search/live?airport=LHR')
            ->assertOk()
            ->assertSee('Heathrow Airport strike disruption hits travel')
            ->assertDontSee('security strike chaos in 2025');
    }

    public function test_quick_save_without_publication_date_is_rejected(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $country->id]);
        $user = $this->makeUser('undated-save@example.com');

        $payload = [
            'airport_code' => 'LHR',
            'title' => 'Heathrow Airport strike disruption hits travel',
            'url' => 'https://www.reuters.com/undated-save-1',
            'source' => 'Reuters',
            'tier_label' => 'Reputable',
            'search_date' => '2026-05-14',
            'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
        ];

        $this->actingAs($user)
            ->post('/search/live/save', $payload)
            ->assertSessionHasErrors('date');

        // A blank date is rejected too; the searched date is never substituted.
        $payload['date'] = '';
        $this->actingAs($user)
            ->post('/search/live/save', $payload)
            ->assertSessionHasErrors('date');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
        $this->assertDatabaseCount('trusted_domains', 0);
    }

    public function test_quick_save_with_only_article_date_uses_article_date_as_end_date(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $country->id]);
        $user = $this->makeUser('article-date-only@example.com');

        $this->actingAs($user)
            ->post('/search/live/save', [
                'airport_code' => 'LHR',
                'title' => 'Heathrow Airport strike disruption hits travel',
                'url' => 'https://www.reuters.com/article-date-only-1',
                'source' => 'Reuters',
                'tier_label' => 'Reputable',
                'date' => '2026-07-28',
                'snippet' => 'Flights at LHR disrupted amid strike action at Heathrow Airport',
            ])
            ->assertRedirect(route('search.live', ['airport' => 'LHR', 'date' => '28/07/2026']));

        $event = EocEvent::where('source_url', 'https://www.reuters.com/article-date-only-1')->firstOrFail();
        $this->assertSame('2026-07-28', $event->start_date->format('Y-m-d'));
        $this->assertSame('2026-07-28', $event->end_date->format('Y-m-d'));
    }

    public function test_structured_search_blocks_quick_save_for_undated_results_and_links_to_review(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $country->id]);

        $googleRss = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<rss version="2.0"><channel><item>'
            .'<title>Heathrow Airport strike disruption hits travel</title>'
            .'<link>https://www.reuters.com/undated-live-1</link>'
            .'<source url="https://www.reuters.com">Reuters</source>'
            .'<description>Flights at LHR disrupted amid strike action at Heathrow Airport</description>'
            .'</item></channel></rss>';
        Http::fake(['news.google.com/*' => Http::response($googleRss, 200)]);

        $response = $this->actingAs($this->makeUser('undated-view@example.com'))
            ->get('/search/live?airport=LHR');

        $response->assertOk();
        $response->assertSee('Heathrow Airport strike disruption hits travel');
        $response->assertSee('Date not stated');
        $response->assertSee('quick-save is disabled without a publication date');
        $response->assertSee('Review in Live Search');
        $response->assertDontSee('/search/live/save');
    }

    public function test_claim_live_search_blocks_quick_save_for_undated_results(): void
    {
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $de = Country::create(['name' => 'Germany', 'code' => 'DE']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Main Airport', 'city' => 'Frankfurt', 'country_id' => $de->id]);

        $claim = Claim::create([
            'internal_id' => 'CLM-UNDATED-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'LH123',
            'airline_name' => 'Lufthansa',
            'dep_airport' => 'LHR',
            'arr_airport' => 'FRA',
            'dep_date' => '2026-05-14',
        ]);

        $googleRss = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<rss version="2.0"><channel><item>'
            .'<title>Heathrow Airport strike disruption hits travel</title>'
            .'<link>https://www.reuters.com/undated-claim-1</link>'
            .'<source url="https://www.reuters.com">Reuters</source>'
            .'<description>Flights at LHR disrupted amid strike action at Heathrow Airport, also FRA Frankfurt Airport disrupted</description>'
            .'</item></channel></rss>';

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'disruption_cause' => ['type' => 'choice', 'choice' => 'strike', 'confidence' => 0.9],
                    'affected_airlines' => ['type' => 'choice', 'choice' => 'single', 'confidence' => 0.9],
                    'affected_airports' => ['type' => 'noul', 'noul' => 0.5],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 3],
            ], 200),
        ]);

        $response = $this->actingAs($this->makeUser('undated-claim@example.com'))
            ->get(route('claims.live-search', $claim));

        $response->assertOk();
        $response->assertSee('Heathrow Airport strike disruption hits travel');
        $response->assertSee('Date not stated');
        $response->assertSee('quick-save is disabled without a publication date');
        $response->assertSee('Review in Live Search');
        $response->assertDontSee('/search/live/save');
    }
}
