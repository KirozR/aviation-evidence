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

    private function fakeEngines(): void
    {
        $googleRss = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
          <item>
            <title>Heathrow Airport strike disruption hits travel</title>
            <link>https://example.com/news-1</link>
            <pubDate>Thu, 14 May 2026 09:00:00 GMT</pubDate>
            <source url="https://www.reuters.com">Reuters</source>
            <description>Flights at LHR disrupted amid strike action nationwide across UK airports</description>
          </item>
        </channel></rss>
        XML;

        $bingHtml = '<html><body><ol><li class="b_algo"><h2><a href="https://www.bbc.com/news/bing-1">Heathrow Airport LHR strike latest</a></h2><p>Disruption also reported at FRA Frankfurt Airport</p></li></ol></body></html>';

        Http::fake([
            'api.gdeltproject.org/*' => Http::response([
                'articles' => [[
                    'title' => 'Lufthansa strike hits Frankfurt FRA airport closures',
                    'url' => 'https://www.reuters.com/gdelt-1',
                    'seendate' => '20260514T090000Z',
                    'domain' => 'www.reuters.com',
                ]],
            ], 200),
            'news.google.com/*' => Http::response($googleRss, 200),
            'www.bing.com/*' => Http::response($bingHtml, 200),
            'en.wikipedia.org/*' => Http::response([
                'query' => ['search' => [[
                    'title' => 'Gatwick Airport drone incident',
                    'snippet' => 'flights cancelled at Gatwick Airport following drone sightings',
                ]]],
            ], 200),
            'html.duckduckgo.com/*' => Http::response('<html><body>anomaly bot check</body></html>', 200),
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
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt am Main Airport', 'country_id' => $fra->id]);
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
        $response->assertSee('Heathrow Airport strike disruption hits travel');
        $response->assertSee('FRA');
        $response->assertSee('nationwide');
        $response->assertSee('Test Strike Judgment');
        $response->assertSee('Sources that could not be searched');
        $response->assertSee('Filtered out');
        $response->assertSee('Reputable');
        // Dates are displayed in European format.
        $response->assertSee('14/05/2026');

        // Second request is served from the cache: the cached payload must
        // render identically (plain arrays only, no Eloquent objects).
        $this->actingAs($user)
            ->get('/search/live?airport=LHR&date=2026-05-14')
            ->assertOk()
            ->assertSee('Analytical Report')
            ->assertSee('FRA');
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
}
