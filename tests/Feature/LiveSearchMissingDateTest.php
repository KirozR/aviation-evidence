<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use App\Services\Search\ReportTokenStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchMissingDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.searxng.url' => null,
            'services.live_search.ai_analysis' => false,
        ]);
        Cache::flush();

        Http::preventStrayRequests();
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => 'missing-date-tester@example.com',
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);
    }

    private function makeNetherlandsAirports(): void
    {
        $nl = Country::create(['name' => 'Netherlands', 'code' => 'NL']);
        Airport::create(['iata_code' => 'AMS', 'name' => 'Amsterdam Airport Schiphol', 'city' => 'Amsterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'RTM', 'name' => 'Rotterdam The Hague Airport', 'city' => 'Rotterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'EIN', 'name' => 'Eindhoven Airport', 'city' => 'Eindhoven', 'country_id' => $nl->id]);
    }

    private function item(
        string $title,
        string $link,
        ?string $date,
        string $sourceName,
        string $sourceUrl,
        string $description
    ): string {
        $pub = $date !== null
            ? '<pubDate>'.Carbon::parse($date)->format('D, d M Y H:i:s').' GMT</pubDate>'
            : '';

        return '<item>'
            .'<title>'.htmlspecialchars($title, ENT_XML1).'</title>'
            .'<link>'.htmlspecialchars($link, ENT_XML1).'</link>'
            .$pub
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

    private function askUrl(string $question): string
    {
        return '/search/live?'.http_build_query(['q' => $question]);
    }

    public function test_dated_search_keeps_strong_undated_inline_and_moves_weak_undated_to_separate_section(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/md-dated-reuters',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
            $this->item(
                'Schiphol official notice: airport strike disruption',
                'https://news.google.com/rss/articles/md-undated-official',
                null,
                'Schiphol',
                'https://www.schiphol.nl',
                'Amsterdam Airport Schiphol AMS warns of strike disruption to flights.'
            ),
            $this->item(
                'Amsterdam airport strike: travelers face delays',
                'https://news.google.com/rss/articles/md-undated-local',
                null,
                'WJLA',
                'https://www.wjla.com',
                'Flights at Amsterdam Airport Schiphol AMS disrupted by strike action.'
            ),
            $this->item(
                'Amsterdam Schiphol strike chaos reported',
                'https://news.google.com/rss/articles/md-undated-unverified',
                null,
                'Unknown Travel News',
                'https://unknown-travel-news.example.com',
                'Strike action disrupted flights at Amsterdam Airport Schiphol AMS.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('Date not stated (2)');
        $response->assertSee('Date not stated');
        $response->assertSee('Schiphol official notice: airport strike disruption');
        $response->assertSee('Amsterdam airport strike: travelers face delays');
        $response->assertSee('Amsterdam Schiphol strike chaos reported');
        $response->assertSee('cannot be selected for approval');

        $result = $response->viewData('result');
        $report = $result['report'];

        $this->assertSame('ok', $report['status']);
        $this->assertSame(2, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['total_groups']);
        $this->assertSame(2, $report['counts']['undated_total']);
        $this->assertCount(2, $report['sources']);
        $this->assertCount(2, $report['undated_sources']);

        $sourcesByUrl = collect($report['sources'])->keyBy('url');
        $this->assertFalse($sourcesByUrl['https://news.google.com/rss/articles/md-dated-reuters']['dateMissing']);
        $this->assertTrue($sourcesByUrl['https://news.google.com/rss/articles/md-undated-official']['dateMissing']);
        $this->assertNull($sourcesByUrl['https://news.google.com/rss/articles/md-undated-official']['date']);

        $undatedByUrl = collect($report['undated_sources'])->keyBy('url');
        $this->assertTrue($undatedByUrl['https://news.google.com/rss/articles/md-undated-local']['dateMissing']);
        $this->assertSame('Local news', $undatedByUrl['https://news.google.com/rss/articles/md-undated-local']['tierLabel']);
        $this->assertTrue($undatedByUrl['https://news.google.com/rss/articles/md-undated-unverified']['dateMissing']);
        $this->assertSame('Unverified', $undatedByUrl['https://news.google.com/rss/articles/md-undated-unverified']['tierLabel']);
        $this->assertFalse($undatedByUrl['https://news.google.com/rss/articles/md-undated-local']['isPrimaryEvidence']);
        $this->assertFalse($undatedByUrl['https://news.google.com/rss/articles/md-undated-local']['scopeProbe']);

        $this->assertSame('2026-06-05', $report['source_dates']['earliest']);
        $this->assertSame('2026-06-05', $report['source_dates']['latest']);
        $this->assertSame(3, $report['source_dates']['missing_count']);

        // The undated Official group stays visible but never lifts confidence:
        // only the dated Reputable group counts.
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString('trust rests on 1 Reputable/Local source(s)', $report['confidence']['explanation']);
        $this->assertStringContainsString('3 source(s) without a publication date are not counted', $report['confidence']['explanation']);

        $this->assertContains(
            '3 source(s) carry no publication date; they cannot confirm the searched date.',
            $report['gaps']
        );

        $token = $result['report_token'];
        $this->assertIsString($token);
        $tokenData = app(ReportTokenStore::class)->get($token);
        $this->assertNotNull($tokenData);
        $this->assertCount(2, $tokenData['sources']);
        $tokenUrls = array_column($tokenData['sources'], 'url');
        $this->assertContains('https://news.google.com/rss/articles/md-undated-official', $tokenUrls);
        $this->assertNotContains('https://news.google.com/rss/articles/md-undated-local', $tokenUrls);
        $this->assertNotContains('https://news.google.com/rss/articles/md-undated-unverified', $tokenUrls);
        $tokenByUrl = collect($tokenData['sources'])->keyBy('url');
        $this->assertFalse($tokenByUrl['https://news.google.com/rss/articles/md-dated-reuters']['dateMissing']);
        $this->assertTrue($tokenByUrl['https://news.google.com/rss/articles/md-undated-official']['dateMissing']);
        $this->assertNull($tokenByUrl['https://news.google.com/rss/articles/md-undated-official']['date']);
    }

    public function test_dated_search_with_only_undated_weak_sources_stays_visible_but_has_no_primary_evidence_or_dates(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->rss([
            $this->item(
                'Amsterdam airport strike: travelers face delays',
                'https://news.google.com/rss/articles/md-only-local',
                null,
                'WJLA',
                'https://www.wjla.com',
                'Flights at Amsterdam Airport Schiphol AMS disrupted by strike action.'
            ),
            $this->item(
                'Amsterdam Schiphol strike chaos reported',
                'https://news.google.com/rss/articles/md-only-unverified',
                null,
                'Unknown Travel News',
                'https://unknown-travel-news.example.com',
                'Strike action disrupted flights at Amsterdam Airport Schiphol AMS.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Date not stated (2)');

        $report = $response->viewData('result')['report'];

        $this->assertSame('ok', $report['status']);
        $this->assertSame([], $report['sources']);
        $this->assertCount(2, $report['undated_sources']);
        $this->assertSame(0, $report['counts']['total']);
        $this->assertSame(2, $report['counts']['undated_total']);
        $this->assertNull($report['source_dates']['earliest']);
        $this->assertNull($report['source_dates']['latest']);
        $this->assertSame(2, $report['source_dates']['missing_count']);
        $this->assertSame('low', $report['confidence']['level']);
        $this->assertStringContainsString('capped at low', $report['confidence']['explanation']);
        $this->assertContains(
            'Sources found carry no usable publication date; event dates cannot be confirmed from them.',
            $report['gaps']
        );
        // Asked date is still shown as the suggested event date range (the
        // question date), never derived from undated sources.
        $this->assertSame('2026-06-05', $report['suggested_scope']['date_from']);
        $this->assertFalse($report['date_range']['dates_from_sources']);
    }

    public function test_undated_search_keeps_undated_inline_flagged_and_excludes_them_from_dates_and_confidence(): void
    {
        $this->makeNetherlandsAirports();
        $recent = now()->subDays(10)->toDateString();

        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/md-undated-search-reuters-dated',
                $recent,
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike.'
            ),
            $this->item(
                'Amsterdam airport strike hits travelers',
                'https://news.google.com/rss/articles/md-undated-search-reuters-undated',
                null,
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol disrupted by strike action.'
            ),
            $this->item(
                'Schiphol official notice: airport strike disruption',
                'https://news.google.com/rss/articles/md-undated-search-official-undated',
                null,
                'Schiphol',
                'https://www.schiphol.nl',
                'Amsterdam Airport Schiphol AMS warns of strike disruption to flights.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('name="dates_confirmed"', false);
        $response->assertSee('value="accepted"', false);
        $response->assertSee('Check the dates before approving');
        $response->assertSee('Prefilled from source publication dates');

        $report = $response->viewData('result')['report'];

        $this->assertSame('ok', $report['status']);
        $this->assertSame([], $report['undated_sources']);
        $this->assertCount(3, $report['sources']);

        $sourcesByUrl = collect($report['sources'])->keyBy('url');
        $this->assertFalse($sourcesByUrl['https://news.google.com/rss/articles/md-undated-search-reuters-dated']['dateMissing']);
        $this->assertTrue($sourcesByUrl['https://news.google.com/rss/articles/md-undated-search-reuters-undated']['dateMissing']);
        $this->assertTrue($sourcesByUrl['https://news.google.com/rss/articles/md-undated-search-official-undated']['dateMissing']);

        // Equal-tier dated copy ranks above the undated one after the -10 penalty.
        $sortedUrls = array_column($report['sources'], 'url');
        $this->assertLessThan(
            array_search('https://news.google.com/rss/articles/md-undated-search-reuters-undated', $sortedUrls, true),
            array_search('https://news.google.com/rss/articles/md-undated-search-reuters-dated', $sortedUrls, true)
        );

        $this->assertSame($recent, $report['source_dates']['earliest']);
        $this->assertSame($recent, $report['source_dates']['latest']);
        $this->assertSame(2, $report['source_dates']['missing_count']);

        // Only the dated Reputable group counts toward confidence, even though
        // an undated Official source is listed inline.
        $this->assertSame('medium', $report['confidence']['level']);
        $this->assertStringContainsString('trust rests on 1 Reputable/Local source(s)', $report['confidence']['explanation']);
        $this->assertStringContainsString('2 source(s) without a publication date are not counted', $report['confidence']['explanation']);

        $this->assertSame($recent, $report['suggested_scope']['date_from']);
        $this->assertSame($recent, $report['suggested_scope']['date_to']);
        $this->assertTrue($report['date_range']['dates_from_sources']);
        $this->assertContains(
            'Suggested dates use source publication dates because no event dates were given — confirm before saving.',
            $report['gaps']
        );
    }

    public function test_undated_search_with_only_undated_sources_caps_confidence_low_and_suggests_no_dates(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/md-all-undated-reuters',
                null,
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike?'));

        $response->assertOk();
        $response->assertSee('Research Report');

        $report = $response->viewData('result')['report'];

        $this->assertSame('ok', $report['status']);
        $this->assertCount(1, $report['sources']);
        $this->assertTrue($report['sources'][0]['dateMissing']);
        $this->assertNull($report['source_dates']['earliest']);
        $this->assertNull($report['source_dates']['latest']);
        $this->assertSame(1, $report['source_dates']['missing_count']);
        $this->assertSame('low', $report['confidence']['level']);
        $this->assertStringContainsString('capped at low', $report['confidence']['explanation']);
        $this->assertNull($report['suggested_scope']['date_from']);
        $this->assertNull($report['suggested_scope']['date_to']);
        $this->assertFalse($report['date_range']['dates_from_sources']);
        $this->assertNotContains(
            'Suggested dates use source publication dates because no event dates were given — confirm before saving.',
            $report['gaps']
        );
    }

    public function test_approval_of_undated_source_uses_reviewed_event_dates_and_never_prefilled_source_dates(): void
    {
        $this->makeNetherlandsAirports();
        $recent = now()->subDays(10)->toDateString();
        $eventDate = now()->subDays(12)->toDateString();

        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/md-approval-dated-reuters',
                $recent,
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike.'
            ),
            $this->item(
                'Amsterdam airport strike hits travelers',
                'https://news.google.com/rss/articles/md-approval-undated-reuters',
                null,
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol disrupted by strike action.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->get($this->askUrl('Did AMS airport have a strike?'));
        $response->assertOk();
        $response->assertSee('Check the dates before approving');
        $response->assertSee('Prefilled from source publication dates');

        $result = $response->viewData('result');
        $report = $result['report'];
        $this->assertTrue($report['date_range']['dates_from_sources']);
        $this->assertSame($recent, $report['suggested_scope']['date_from']);
        $undated = collect($report['sources'])->firstWhere('url', 'https://news.google.com/rss/articles/md-approval-undated-reuters');
        $this->assertNotNull($undated);
        $this->assertTrue($undated['dateMissing']);
        $this->assertNull($undated['date']);

        $this->actingAs($user)
            ->post('/search/live/approve', [
                'report_token' => $result['report_token'],
                'reviewed' => '1',
                'dates_confirmed' => 'accepted',
                'source_url' => $undated['url'],
                'event_type' => 'airline_strike',
                'description' => 'Reviewer-confirmed event dates for undated source.',
                'start_date' => $eventDate,
                'end_date' => $eventDate,
                'scope' => 'airport',
                'airports' => ['AMS'],
            ])
            ->assertRedirect(route('search.live'));

        $event = EocEvent::firstOrFail();
        $this->assertSame($eventDate, $event->start_date->format('Y-m-d'));
        $this->assertSame($eventDate, $event->end_date->format('Y-m-d'));
        $this->assertNotSame($recent, $event->start_date->format('Y-m-d'));
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
    }
}
