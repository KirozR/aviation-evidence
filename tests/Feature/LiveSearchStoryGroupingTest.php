<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use App\Services\Search\LiveSearchService;
use App\Services\Search\ReportTokenStore;
use App\Services\Search\SearchIntentParser;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchStoryGroupingTest extends TestCase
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
            'services.live_search.ai_analysis' => false,
            'services.live_search.provider' => null,
            'services.live_search.model' => null,
            'services.live_search.timeout' => 5,
            'services.nvidia_ai_enabled' => true,
            'services.nvidia.key' => '',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'feature-test-model',
            'services.nemotron_decision.key' => '',
            'services.ai.provider' => 'nvidia',
            'services.freellmapi.key' => '',
        ]);
        config(['session.serialization' => 'php']);

        Http::preventStrayRequests();
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => 'story-grouping-tester@example.com',
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);
    }

    private function makeNetherlandsAirports(): Country
    {
        $nl = Country::create(['name' => 'Netherlands', 'code' => 'NL']);
        Airport::create(['iata_code' => 'AMS', 'name' => 'Amsterdam Airport Schiphol', 'city' => 'Amsterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'RTM', 'name' => 'Rotterdam The Hague Airport', 'city' => 'Rotterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'EIN', 'name' => 'Eindhoven Airport', 'city' => 'Eindhoven', 'country_id' => $nl->id]);

        return $nl;
    }

    private function item(string $title, string $link, string $date, string $sourceName, string $sourceUrl, string $description): string
    {
        $pub = Carbon::parse($date)->format('D, d M Y H:i:s').' GMT';

        return '<item>'
            .'<title>'.htmlspecialchars($title, ENT_XML1).'</title>'
            .'<link>'.htmlspecialchars($link, ENT_XML1).'</link>'
            .'<pubDate>'.$pub.'</pubDate>'
            .'<source url="'.htmlspecialchars($sourceUrl, ENT_XML1).'">'.htmlspecialchars($sourceName, ENT_XML1).'</source>'
            .'<description>'.htmlspecialchars($description, ENT_XML1).'</description>'
            .'</item>';
    }

    /**
     * @param  list<string>  $items
     */
    private function rss(array $items): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel>'.implode('', $items).'</channel></rss>';
    }

    private function askUrl(string $question, array $extra = []): string
    {
        return '/search/live?'.http_build_query(array_merge(['q' => $question], $extra));
    }

    private const ReutersUrl = 'https://news.google.com/rss/articles/reuters-ams-strike';

    private const MsnUrl = 'https://news.google.com/rss/articles/msn-ams-strike';

    private function reutersStrikeItem(): string
    {
        return $this->item(
            'Amsterdam Schiphol Airport strike disrupts flights',
            self::ReutersUrl,
            '2026-06-05',
            'Reuters',
            'https://www.reuters.com',
            'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
        );
    }

    private function msnDuplicateItem(): string
    {
        return $this->item(
            'Amsterdam Schiphol Airport strike disrupts flights - MSN',
            self::MsnUrl,
            '2026-06-05',
            'MSN',
            'https://www.msn.com',
            'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
        );
    }

    private function duplicateRss(): string
    {
        return $this->rss([$this->reutersStrikeItem(), $this->msnDuplicateItem()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function aiPayload(array $content): array
    {
        return [
            'id' => 'chatcmpl-story-groups',
            'model' => 'feature-test-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => json_encode($content)],
                'finish_reason' => 'stop',
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validAiContent(array $overrides = []): array
    {
        return array_merge([
            'summary' => 'Flights at AMS were cancelled amid a strike on 5 June 2026 [S1]; a duplicate copy carried the same report [S2].',
            'suggested_scope' => [
                'scope' => 'airport',
                'airports' => ['AMS'],
                'date_from' => '2026-06-05',
                'date_to' => '2026-06-05',
                'rationale' => 'Advisory rationale from model.',
            ],
            'affected_airports' => ['AMS'],
            'dates' => ['2026-06-05'],
            'gaps' => ['Advisory caveat.'],
            'source_ids' => ['S1', 'S2'],
        ], $overrides);
    }

    public function test_reuters_and_msn_syndicated_copies_group_once_and_render_all_links(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->duplicateRss(), 200)]);
        $user = $this->makeUser();
        $question = 'Did AMS airport have a strike on 5 June 2026?';

        $response = $this->actingAs($user)->get($this->askUrl($question));

        $response->assertOk();
        $response->assertSee('from 2 kept source(s) across 1 story group(s)');
        $response->assertSee('Story group G1');
        $response->assertSee('2 linked copies of the same story');
        $response->assertSee('Primary');
        $response->assertSee('Duplicate copy');
        $response->assertSee('AMS (Amsterdam Airport Schiphol) — primary sources: 1 (2 source row(s))');
        $response->assertSee(self::ReutersUrl);
        $response->assertSee(self::MsnUrl);
        $response->assertSee('value="'.self::ReutersUrl.'" required checked', false);
        $response->assertSee('selecting an alternate uses that copy');
        $response->assertDontSee('Official');

        $result = $response->viewData('result');
        $report = $result['report'];

        $this->assertSame(2, $result['totalFound']);
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_sources']);
        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertSame(1, $report['counts']['by_tier']['Reputable']);
        $this->assertSame(1, $report['counts']['by_tier']['Unverified']);
        $this->assertSame(1, $report['counts']['by_tier_groups']['Reputable']);
        $this->assertSame(0, $report['counts']['by_tier_groups']['Unverified']);
        $this->assertSame(0, $report['counts']['probe_total']);
        $this->assertCount(1, $report['source_groups']);
        $this->assertCount(2, $report['sources']);

        $group = $report['source_groups'][0];
        $this->assertSame('G1', $group['group_id']);
        $this->assertSame('S1', $group['primary_source_id']);
        $this->assertSame(['S1', 'S2'], $group['source_ids']);
        $this->assertSame(2, $group['source_count']);
        $this->assertSame('Reuters', $group['primary']['publisher']);
        $this->assertCount(1, $group['alternates']);
        $this->assertSame('S2', $group['alternates'][0]['source_id']);

        $primary = $report['sources'][0];
        $alternate = $report['sources'][1];
        $this->assertSame(self::ReutersUrl, $primary['url']);
        $this->assertSame('S1', $primary['source_id']);
        $this->assertSame('G1', $primary['group_id']);
        $this->assertTrue($primary['is_group_primary']);
        $this->assertSame('Reuters', $primary['publisher']);
        $this->assertSame('reuters.com', $primary['publisherDomain']);
        $this->assertSame('Reputable', $primary['tierLabel']);
        $this->assertTrue($primary['publisherResolved']);

        $this->assertSame(self::MsnUrl, $alternate['url']);
        $this->assertSame('S2', $alternate['source_id']);
        $this->assertSame('G1', $alternate['group_id']);
        $this->assertFalse($alternate['is_group_primary']);
        $this->assertSame('Unverified', $alternate['tierLabel']);
        $this->assertSame(4, $alternate['tier']);
        $this->assertFalse($alternate['publisherResolved']);
        $this->assertSame('Publisher not identified', $alternate['publisher']);

        $ams = collect($report['affected_airports'])->firstWhere('iata', 'AMS');
        $this->assertSame(1, $ams['source_count']);
        $this->assertSame(2, $ams['source_row_count']);

        // Confidence is driven by the one reputable story group, not the copy.
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString('trust rests on 1 Reputable/Local source(s) and 0 Unverified lead(s)', $report['confidence']['explanation']);
        $this->assertStringContainsString('1 story group(s) (2 source row(s))', $report['summary']);

        $token = $result['report_token'];
        $this->assertIsString($token);
        $tokenData = app(ReportTokenStore::class)->get($token);
        $this->assertNotNull($tokenData);
        $this->assertSame('S1', $tokenData['sources'][0]['source_id']);
        $this->assertSame('G1', $tokenData['sources'][0]['group_id']);
        $this->assertTrue($tokenData['sources'][0]['is_group_primary']);
        $this->assertSame('S2', $tokenData['sources'][1]['source_id']);
        $this->assertSame('G1', $tokenData['sources'][1]['group_id']);
        $this->assertFalse($tokenData['sources'][1]['is_group_primary']);
        $this->assertCount(1, $tokenData['source_groups']);

        // New snapshots live under cache v12 with the enabled-engine
        // signature; the old v11 entry is never written.
        $intent = app(SearchIntentParser::class)->parse($question);
        $cacheKey = app(LiveSearchService::class)->questionCacheKey($intent);
        $this->assertStringStartsWith('live-search:v12:question:', $cacheKey);
        $this->assertTrue(Cache::has($cacheKey));
        $this->assertFalse(Cache::has('live-search:v11:question:'.sha1((string) json_encode($intent->canonical()))));
        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_google_news_redirect_and_brave_direct_url_group_as_one_story_without_inflating_confidence(): void
    {
        $this->makeNetherlandsAirports();
        config(['services.brave_search.key' => 'test-brave-key']);

        $googleRss = $this->rss([$this->item(
            'Amsterdam Schiphol Airport strike disrupts flights',
            self::ReutersUrl,
            '2026-06-05',
            'Reuters',
            'https://www.reuters.com',
            'Amsterdam Schiphol Airport strike disrupts flights Reuters'
        )]);
        $braveUrl = 'https://www.reuters.com/world/europe/ams-strike-2026-06-05/';
        $brave = ['web' => ['results' => [[
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => $braveUrl,
            'description' => 'A walkout over pay grounded flights at Amsterdam Schiphol on Friday.',
            'page_age' => '2026-06-05T09:30:00Z',
        ]]]];

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Story group G1');
        $response->assertSee('2 linked copies of the same story');
        $response->assertSee($braveUrl);
        $response->assertSee(self::ReutersUrl);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'api.search.brave.com')) {
                return false;
            }
            $params = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);

            return ($params['freshness'] ?? null) === '2026-06-05to2026-06-05'
                && ($params['count'] ?? null) === '20'
                && ($params['country'] ?? null) === 'GB'
                && ($params['search_lang'] ?? null) === 'en';
        });

        $result = $response->viewData('result');
        $report = $result['report'];

        $this->assertSame(2, $result['totalFound']);
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_sources']);
        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertSame(2, $report['counts']['by_tier']['Reputable']);
        $this->assertSame(1, $report['counts']['by_tier_groups']['Reputable']);
        $this->assertSame(0, $report['counts']['by_tier_groups']['Unverified']);
        $this->assertCount(1, $report['source_groups']);
        $this->assertCount(2, $report['sources']);

        $group = $report['source_groups'][0];
        $this->assertSame('G1', $group['group_id']);
        $this->assertSame(2, $group['source_count']);
        $this->assertSame($braveUrl, $group['primary']['url']);
        $this->assertSame('Brave Search', $group['primary']['engine']);
        $this->assertSame('reuters.com', $group['primary']['publisherDomain']);
        $this->assertCount(1, $group['alternates']);
        $this->assertSame(self::ReutersUrl, $group['alternates'][0]['url']);
        $this->assertSame('Google News', $group['alternates'][0]['engine']);

        // One group counts once for trust even though both engines returned
        // the same article.
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString(
            'trust rests on 1 Reputable/Local source(s) and 0 Unverified lead(s)',
            $report['confidence']['explanation']
        );
        $this->assertStringContainsString('1 story group(s) (2 source row(s))', $report['summary']);
        $this->assertSame('2026-06-05', $report['source_dates']['earliest']);
        $this->assertSame('2026-06-05', $report['source_dates']['latest']);
        $this->assertSame(0, $report['source_dates']['missing_count']);
    }

    public function test_undated_brave_web_result_is_listed_separately_and_never_counts_as_dated_evidence(): void
    {
        $this->makeNetherlandsAirports();
        config(['services.brave_search.key' => 'test-brave-key']);

        $googleRss = $this->rss([$this->item(
            'Amsterdam Schiphol Airport strike disrupts flights',
            self::ReutersUrl,
            '2026-06-05',
            'Reuters',
            'https://www.reuters.com',
            'Amsterdam Schiphol Airport strike disrupts flights Reuters'
        )]);
        $braveUrl = 'https://unknown-news.example/amsterdam-schiphol-strike';
        $brave = ['web' => ['results' => [[
            'title' => 'Amsterdam Schiphol Airport strike grounds flights',
            'url' => $braveUrl,
            'description' => 'Amsterdam Schiphol airport walkout cancelled flights on 5 June 2026.',
        ]]]];

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            'api.search.brave.com/*' => Http::response($brave, 200),
        ]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Date not stated (1)');
        $response->assertSee($braveUrl);
        $response->assertSee('1 additional source(s) carry no publication date');

        $result = $response->viewData('result');
        $report = $result['report'];

        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertSame(1, $report['counts']['undated_total']);
        $this->assertCount(1, $report['sources']);
        $this->assertCount(1, $report['undated_sources']);
        $undated = $report['undated_sources'][0];
        $this->assertSame($braveUrl, $undated['url']);
        $this->assertNull($undated['date']);
        $this->assertTrue($undated['dateMissing']);
        $this->assertFalse($undated['isPrimaryEvidence']);
        $this->assertSame(1, $report['source_dates']['missing_count']);
        $this->assertSame('2026-06-05', $report['source_dates']['earliest']);
        $this->assertSame('2026-06-05', $report['source_dates']['latest']);
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString(
            'trust rests on 1 Reputable/Local source(s) and 0 Unverified lead(s)',
            $report['confidence']['explanation']
        );
        $this->assertStringContainsString('1 source(s) without a publication date are not counted', $report['confidence']['explanation']);
    }

    public function test_primary_approval_uses_reuters_publisher_grade_and_learns_domain(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->duplicateRss(), 200)]);
        $user = $this->makeUser();

        $first = $this->actingAs($user)->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));
        $first->assertOk();
        $result = $first->viewData('result');
        $token = $result['report_token'];
        $primary = $result['report']['sources'][0];

        $this->actingAs($user)->post('/search/live/approve', [
            'report_token' => $token,
            'reviewed' => '1',
            'dates_confirmed' => 'accepted',
            'source_url' => $primary['url'],
            'event_type' => 'airline_strike',
            'description' => 'Human-reviewed grouped event',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
            'scope' => 'airport',
            'airports' => ['AMS'],
        ])->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
        $this->assertSame(self::ReutersUrl, $event->source_url);
        $this->assertSame('Reuters', $event->source_name);
        $this->assertSame(1, AuditLog::where('action', 'create_eoc_from_live_search_approval')->count());
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'reuters.com', 'tier' => 'Reputable']);
        $this->assertNull(app(ReportTokenStore::class)->get($token));
    }

    public function test_alternate_copy_approval_stays_unverified_lead_and_never_learns_platform_host(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->duplicateRss(), 200)]);
        $user = $this->makeUser();

        $first = $this->actingAs($user)->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));
        $first->assertOk();
        $result = $first->viewData('result');
        $token = $result['report_token'];
        $alternate = collect($result['report']['sources'])->firstWhere('url', self::MsnUrl);
        $this->assertNotNull($alternate);
        $this->assertSame('Unverified', $alternate['tierLabel']);
        $this->assertFalse($alternate['publisherResolved']);

        $this->actingAs($user)->post('/search/live/approve', [
            'report_token' => $token,
            'reviewed' => '1',
            'dates_confirmed' => 'accepted',
            'source_url' => $alternate['url'],
            'event_type' => 'airline_strike',
            'description' => 'Human chose the syndicated copy',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
            'scope' => 'airport',
            'airports' => ['AMS'],
        ])->assertRedirect(route('search.live'))->assertSessionHas('success');

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('unverified_lead', $event->grade);
        $this->assertFalse($event->is_verified);
        $this->assertSame(self::MsnUrl, $event->source_url);
        $this->assertSame('www.msn.com', $event->source_name);
        $this->assertSame(1, AuditLog::where('action', 'create_eoc_from_live_search_approval')->count());
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'news.google.com']);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'www.msn.com']);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'msn.com']);
        $this->assertNull(app(ReportTokenStore::class)->get($token));
    }

    public function test_different_event_same_airport_and_date_stays_in_separate_groups(): void
    {
        $this->makeNetherlandsAirports();
        $rss = $this->rss([
            $this->reutersStrikeItem(),
            $this->item(
                'Amsterdam Schiphol Airport storm floods runway',
                'https://news.google.com/rss/articles/reuters-ams-storm',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Heavy storm flooding closed runway areas at AMS Amsterdam Airport Schiphol on 5 June 2026.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did a strike or storm disrupt AMS airport on 5 June 2026?'));

        $response->assertOk();
        $response->assertDontSee('Story group G1');

        $report = $response->viewData('result')['report'];
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_groups']);
        $this->assertSame(2, $report['counts']['by_tier_groups']['Reputable']);
        $this->assertCount(2, $report['sources']);
        $this->assertCount(2, $report['source_groups']);
        $this->assertNotSame($report['sources'][0]['group_id'], $report['sources'][1]['group_id']);
        $this->assertTrue($report['sources'][0]['is_group_primary']);
        $this->assertTrue($report['sources'][1]['is_group_primary']);
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString('2 Reputable/Local source(s) and 0 Unverified lead(s)', $report['confidence']['explanation']);
    }

    public function test_official_source_and_reuters_report_stay_separate_groups(): void
    {
        $this->makeNetherlandsAirports();
        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/schiphol-official',
                '2026-06-05',
                'Schiphol',
                'https://www.schiphol.nl',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
            $this->reutersStrikeItem(),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertDontSee('Story group G1');
        $response->assertSee('Official');

        $report = $response->viewData('result')['report'];
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_groups']);
        $this->assertSame(1, $report['counts']['by_tier_groups']['Official']);
        $this->assertSame(1, $report['counts']['by_tier_groups']['Reputable']);
        $this->assertSame('high', $report['confidence']['level']);
        $this->assertCount(2, $report['sources']);
        $this->assertCount(2, $report['source_groups']);
        $tiers = array_column($report['sources'], 'tierLabel');
        $this->assertContains('Official', $tiers);
        $this->assertContains('Reputable', $tiers);
    }

    public function test_reuters_and_ap_independent_reports_are_not_grouped(): void
    {
        $this->makeNetherlandsAirports();
        $rss = $this->rss([
            $this->reutersStrikeItem(),
            $this->item(
                'Schiphol strike grounds flights in Amsterdam',
                'https://news.google.com/rss/articles/ap-ams-strike',
                '2026-06-05',
                'Associated Press',
                'https://apnews.com',
                'A strike at AMS Amsterdam Airport Schiphol grounded flights on 5 June 2026.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertDontSee('Story group G1');

        $report = $response->viewData('result')['report'];
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_groups']);
        $this->assertSame(2, $report['counts']['by_tier_groups']['Reputable']);
        $this->assertCount(2, $report['sources']);
        $this->assertCount(2, $report['source_groups']);
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString('2 Reputable/Local source(s)', $report['confidence']['explanation']);
    }

    public function test_probe_results_are_grouped_separately_and_never_merged_into_primary_groups(): void
    {
        $this->makeNetherlandsAirports();
        $primaryRss = $this->duplicateRss();
        $probeRss = $this->rss([
            $this->item(
                'Netherlands airports strike: RTM and EIN affected',
                'https://news.google.com/rss/articles/reuters-probe-strike',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Rotterdam The Hague Airport RTM and Eindhoven Airport EIN were affected by strikes at airports across the Netherlands.'
            ),
            $this->item(
                'Netherlands airports strike: RTM and EIN affected - MSN',
                'https://news.google.com/rss/articles/msn-probe-strike',
                '2026-06-05',
                'MSN',
                'https://www.msn.com',
                'Rotterdam The Hague Airport RTM and Eindhoven Airport EIN were affected by strikes at airports across the Netherlands.'
            ),
        ]);

        Http::fake(function (Request $request) use ($primaryRss, $probeRss) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $q = (string) ($query['q'] ?? '');

            return Http::response(str_contains($q, 'Netherlands airports') ? $probeRss : $primaryRss, 200);
        });

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026, and did it affect any other airport?'));

        $response->assertOk();
        $response->assertSee('Other airports / country-wide check — Netherlands');
        $response->assertSee('from 2 kept source(s) across 1 story group(s)');

        $report = $response->viewData('result')['report'];
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertSame(2, $report['counts']['probe_total']);
        $this->assertSame(1, $report['counts']['probe_groups']);
        $this->assertCount(1, $report['source_groups']);
        $this->assertCount(1, $report['probe']['source_groups']);
        $this->assertCount(2, $report['sources']);
        $this->assertCount(2, $report['probe']['results']);

        $primaryUrls = array_column($report['sources'], 'url');
        $probeUrls = array_column($report['probe']['results'], 'url');
        $this->assertNotContains('https://news.google.com/rss/articles/reuters-probe-strike', $primaryUrls);
        $this->assertNotContains(self::ReutersUrl, $probeUrls);
        foreach ($report['sources'] as $source) {
            $this->assertTrue($source['isPrimaryEvidence']);
            $this->assertFalse($source['scopeProbe']);
            $this->assertSame('G1', $source['group_id']);
        }
        foreach ($report['probe']['results'] as $probeSource) {
            $this->assertFalse($probeSource['isPrimaryEvidence']);
            $this->assertTrue($probeSource['scopeProbe']);
            $this->assertSame('G1', $probeSource['group_id']);
        }
        $probeGroup = $report['probe']['source_groups'][0];
        $this->assertSame('S1', $probeGroup['primary_source_id']);
        $this->assertSame('Reuters', $probeGroup['primary']['publisher']);
        $this->assertSame('S2', $probeGroup['alternates'][0]['source_id']);
        $this->assertFalse($probeGroup['alternates'][0]['isPrimaryEvidence']);

        $affected = collect($report['affected_airports'])->keyBy('iata');
        $this->assertSame(1, $affected['AMS']['source_count']);
        $this->assertSame(2, $affected['AMS']['source_row_count']);
        $this->assertSame(1, $affected['RTM']['probe_source_count']);
        $this->assertSame(2, $affected['RTM']['probe_source_row_count']);
        $this->assertSame(1, $affected['EIN']['probe_source_count']);
        $this->assertSame(2, $affected['EIN']['probe_source_row_count']);
    }

    public function test_ai_receives_grouped_primary_and_alternates_with_stable_ids_and_drops_fake_ids(): void
    {
        $this->makeNetherlandsAirports();
        config([
            'services.live_search.ai_analysis' => true,
            'services.nvidia_ai_enabled' => true,
            'services.nvidia.key' => 'feature-test-nvidia-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'feature-test-model',
            'services.nemotron_decision.key' => 'feature-test-decision-key',
            'services.ai.provider' => 'nvidia',
            'services.freellmapi.key' => '',
        ]);

        $rss = $this->duplicateRss();
        Http::fake(function (Request $request) use ($rss) {
            if (str_contains($request->url(), 'news.google.com')) {
                return Http::response($rss, 200);
            }
            if (str_contains($request->url(), 'integrate.api.nvidia.com')) {
                return Http::response($this->aiPayload($this->validAiContent([
                    'source_ids' => ['S1', 'S2', 'S99'],
                    'extra' => 'ignored',
                ])), 200);
            }

            $this->fail('Unexpected HTTP request to '.$request->url());
        });

        $user = $this->makeUser();
        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSeeInOrder(['AI-assisted synthesis — advisory only', 'Research Report']);
        $response->assertSee('AI-assisted synthesis — advisory only');
        $response->assertSee('Cited sources:');
        $response->assertSee('[S1]');
        $response->assertSee('[S2]');
        $response->assertSee('Story group G1');
        $response->assertSee('Duplicate copy');

        $result = $response->viewData('result');
        $report = $result['report'];
        $synthesis = $report['ai_synthesis'];

        $this->assertSame('ok', $synthesis['status']);
        $this->assertSame(['S1', 'S2'], $synthesis['source_ids']);
        $this->assertCount(2, $synthesis['citations']);
        $this->assertSame('S1', $synthesis['citations'][0]['id']);
        $this->assertSame('Reuters', $synthesis['citations'][0]['publisher']);
        $this->assertSame(self::ReutersUrl, $synthesis['citations'][0]['linkUrl']);
        $this->assertSame('S2', $synthesis['citations'][1]['id']);
        $this->assertSame(self::MsnUrl, $synthesis['citations'][1]['linkUrl']);

        // Deterministic report, grouping and approval token metadata are untouched.
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertSame('Reputable', $report['sources'][0]['tierLabel']);
        $this->assertSame('Unverified', $report['sources'][1]['tierLabel']);
        $this->assertFalse($report['sources'][1]['publisherResolved']);
        $tokenData = app(ReportTokenStore::class)->get($result['report_token']);
        $this->assertNotNull($tokenData);
        $this->assertSame('S1', $tokenData['sources'][0]['source_id']);
        $this->assertSame('G1', $tokenData['sources'][0]['group_id']);
        $this->assertSame('S2', $tokenData['sources'][1]['source_id']);
        $this->assertFalse($tokenData['sources'][1]['is_group_primary']);
        $this->assertCount(1, $tokenData['source_groups']);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'integrate.api.nvidia.com')) {
                return false;
            }
            $body = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
            $system = $body['messages'][0]['content'];
            $this->assertStringContainsString('duplicate or syndicated copies', $system);
            $this->assertStringContainsString('Do not treat alternates as independent confirmation', $system);

            $payload = json_decode($body['messages'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['intent', 'date_anchors', 'source_groups'], array_keys($payload));
            $this->assertCount(1, $payload['source_groups']);
            $group = $payload['source_groups'][0];
            $this->assertSame(['group_id', 'primary', 'alternates'], array_keys($group));
            $this->assertSame('G1', $group['group_id']);
            $this->assertSame(['id', 'publisher', 'date', 'snippet'], array_keys($group['primary']));
            $this->assertSame('S1', $group['primary']['id']);
            $this->assertSame('Reuters', $group['primary']['publisher']);
            $this->assertCount(1, $group['alternates']);
            $this->assertSame(['id', 'publisher', 'date', 'snippet'], array_keys($group['alternates'][0]));
            $this->assertSame('S2', $group['alternates'][0]['id']);
            $this->assertSame('Publisher not identified', $group['alternates'][0]['publisher']);

            $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString(self::ReutersUrl, $encoded);
            $this->assertStringNotContainsString(self::MsnUrl, $encoded);
            $this->assertStringNotContainsString('reuters.com', $encoded);
            $this->assertStringNotContainsString('msn.com', $encoded);
            $this->assertStringNotContainsString('Reputable', $encoded);
            $this->assertStringNotContainsString('Unverified', $encoded);
            $this->assertStringNotContainsString('tierLabel', $encoded);
            $this->assertStringNotContainsString('publisherDomain', $encoded);

            return true;
        });
    }

    public function test_ai_timeout_still_leaves_grouped_deterministic_report_intact(): void
    {
        $this->makeNetherlandsAirports();
        config([
            'services.live_search.ai_analysis' => true,
            'services.nvidia_ai_enabled' => true,
            'services.nvidia.key' => 'feature-test-nvidia-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'feature-test-model',
            'services.nemotron_decision.key' => 'feature-test-decision-key',
            'services.ai.provider' => 'nvidia',
            'services.freellmapi.key' => '',
        ]);

        $rss = $this->duplicateRss();
        Http::fake(function (Request $request) use ($rss) {
            if (str_contains($request->url(), 'news.google.com')) {
                return Http::response($rss, 200);
            }
            if (str_contains($request->url(), 'integrate.api.nvidia.com')) {
                return Http::response(['message' => 'upstream timeout'], 504);
            }

            $this->fail('Unexpected HTTP request to '.$request->url());
        });

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('AI-assisted synthesis timed out');
        $response->assertSee('Story group G1');
        $response->assertSee(self::ReutersUrl);
        $response->assertSee(self::MsnUrl);

        $report = $response->viewData('result')['report'];
        $this->assertSame('timeout', $report['ai_synthesis']['status']);
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(1, $report['counts']['total_groups']);
        $this->assertCount(1, $report['source_groups']);
        $this->assertSame('Reputable', $report['sources'][0]['tierLabel']);
        $this->assertSame('Unverified', $report['sources'][1]['tierLabel']);
    }

    public function test_legacy_cached_report_snapshot_without_source_groups_still_renders_and_issues_token(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->duplicateRss(), 200)]);
        $user = $this->makeUser();
        $question = 'Did AMS airport have a strike on 5 June 2026?';

        $first = $this->actingAs($user)->get($this->askUrl($question));
        $first->assertOk();

        $intent = app(SearchIntentParser::class)->parse($question);
        $cacheKey = app(LiveSearchService::class)->questionCacheKey($intent);
        $cached = Cache::get($cacheKey);
        $this->assertIsArray($cached);

        $report = $cached['report'];
        unset($report['source_groups'], $report['by_tier_groups']);
        unset(
            $report['counts']['total_groups'],
            $report['counts']['total_sources'],
            $report['counts']['by_tier_groups'],
            $report['counts']['probe_groups'],
        );
        foreach ($report['sources'] as &$source) {
            unset($source['source_id'], $source['group_id'], $source['is_group_primary']);
        }
        unset($source);
        foreach ($report['affected_airports'] as &$airport) {
            unset($airport['source_row_count'], $airport['probe_source_row_count']);
        }
        unset($airport);
        unset($report['probe']['source_groups']);
        $cached['report'] = $report;
        Cache::put($cacheKey, $cached, now()->addMinutes(30));

        $legacy = $this->actingAs($user)->get($this->askUrl($question));

        $legacy->assertOk();
        $legacy->assertSee('Research Report');
        $legacy->assertSee('Amsterdam Schiphol Airport strike disrupts flights');
        $legacy->assertSee(self::ReutersUrl);
        $legacy->assertSee(self::MsnUrl);
        $legacy->assertSee('Review and add to EoC');
        $legacy->assertDontSee('Story group G1');
        $legacy->assertDontSee('across 1 story group(s)');

        $result = $legacy->viewData('result');
        $this->assertIsString($result['report_token']);
        $this->assertArrayNotHasKey('source_groups', $result['report']);
        $this->assertCount(2, $result['report']['sources']);
        $this->assertDatabaseCount('eoc_events', 0);
    }

    public function test_affected_airports_distinguishes_probe_only_from_primary_supported(): void
    {
        $this->makeNetherlandsAirports();

        // Create probe-only source for RTM (no primary support)
        $probeRss = $this->rss([
            $this->item(
                'Netherlands airports affected by strike',
                'https://news.google.com/rss/articles/probe-rtm-strike',
                '2026-06-05',
                'News Agency',
                'https://news.example',
                'Rotterdam The Hague Airport RTM was affected by a strike.'
            ),
        ]);

        // Create primary source for AMS
        $primaryRss = $this->rss([
            $this->reutersStrikeItem(),
        ]);

        Http::fake(function (Request $request) use ($primaryRss, $probeRss) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $q = (string) ($query['q'] ?? '');

            return Http::response(str_contains($q, 'Netherlands airports') ? $probeRss : $primaryRss, 200);
        });

        $user = $this->makeUser();
        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026, and did it affect any other airport?'));

        $response->assertOk();

        // Check that probe-only airports show "(probe context only)"
        $response->assertSee('(probe context only)');

        // Check that primary-supported airports show "(primary sources)"
        $response->assertSee('(primary sources)');

        $report = $response->viewData('result')['report'];

        // Verify the affected_airports data has the right flags
        $affected = collect($report['affected_airports'])->keyBy('iata');

        // AMS should be primary supported
        $this->assertTrue($affected['AMS']['is_primary_supported'] ?? false);
        $this->assertFalse($affected['AMS']['is_probe_only'] ?? true);

        // RTM should be probe only
        $this->assertFalse($affected['RTM']['is_primary_supported'] ?? true);
        $this->assertTrue($affected['RTM']['is_probe_only'] ?? false);
    }

    public function test_date_mismatch_warning_shows_when_source_date_differs_from_query(): void
    {
        $this->makeNetherlandsAirports();

        // Source dated 5 June, but user queries about 3 June
        $rss = $this->rss([
            $this->item(
                'AMS airport strike',
                self::ReutersUrl,
                '2026-06-05',  // Different from query date
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
        ]);

        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $user = $this->makeUser();
        // Query asks about 3 June, but source says 5 June
        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 3 June 2026?'));

        $response->assertOk();

        // Should show a date mismatch warning
        $response->assertSee('differ from the queried date');
    }

    public function test_intro_help_copy_shows_google_news_tavily_brave_only(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->duplicateRss();
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $user = $this->makeUser();
        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();

        // Should mention Google News as primary source
        $response->assertSee('Google News');

        // Should NOT mention SearXNG specifically
        $response->assertDontSee('SearXNG');
    }
}
