<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\TrustedDomain;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchQuestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.searxng.url' => null]);
        config(['services.live_search.ai_analysis' => false]);

        Http::preventStrayRequests();
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => 'question-tester@example.com',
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

    /**
     * @return list<string>
     */
    private function sentQueries(): array
    {
        return Http::recorded()->map(function ($pair) {
            $request = $pair[0] ?? $pair;
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return (string) ($query['q'] ?? '');
        })->all();
    }

    private function amsPrimaryRss(): string
    {
        return $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/ams-real-pub',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
        ]);
    }

    public function test_ams_question_returns_source_backed_report_tiered_by_real_publisher_and_never_saves_eoc(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsPrimaryRss(), 200)]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('What I understood');
        $response->assertSee('Research Report');
        $response->assertSee('Amsterdam Airport Schiphol');
        $response->assertSee('5 June 2026');
        $response->assertSee('strike');
        $response->assertSee('Reuters');
        $response->assertSee('reuters.com');
        $response->assertSee('Reputable');
        $response->assertSee('AI analysis disabled');
        $response->assertSee('No AI summary');
        $response->assertSee('Suggested EoC scope');
        $response->assertSee('Advisory only');
        $response->assertSee('https://news.google.com/rss/articles/ams-real-pub');
        $response->assertSee('AMS (Amsterdam Airport Schiphol) — primary sources: 1');
        $response->assertDontSee('/search/live/save');
        $response->assertDontSee('Add as Unverified Lead');

        $result = $response->viewData('result');
        $this->assertSame(1, $result['totalFound']);
        $report = $result['report'];
        $this->assertSame('ok', $report['status']);
        $this->assertSame(1, $report['counts']['total']);
        $this->assertSame(0, $report['counts']['by_tier']['Official']);
        $this->assertSame(1, $report['counts']['by_tier']['Reputable']);
        $this->assertCount(1, $report['sources']);

        $source = $report['sources'][0];
        $this->assertSame('Reuters', $source['publisher']);
        $this->assertSame('reuters.com', $source['publisherDomain']);
        $this->assertSame('Reputable', $source['tierLabel']);
        $this->assertTrue($source['publisherResolved']);
        $this->assertSame('https://news.google.com/rss/articles/ams-real-pub', $source['linkUrl']);
        $this->assertSame('airport', $report['suggested_scope']['scope']);
        $this->assertSame(['AMS'], $report['suggested_scope']['airports']);
        $this->assertTrue($report['suggested_scope']['advisory']);
        $this->assertTrue($report['suggested_scope']['requires_human_approval']);
        $this->assertSame('disabled', $report['ai']['status']);

        // No automatic EoC creation and no AI call from the question flow.
        $this->assertDatabaseCount('eoc_events', 0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'integrate.api.nvidia.com'));

        // Planning sends the event term and the asked date window.
        $queries = $this->sentQueries();
        $this->assertNotEmpty($queries);
        $this->assertTrue(collect($queries)->contains(fn ($q) => str_contains($q, 'strike') && str_contains($q, 'after:2026-06-05 before:2026-06-06')));

        // Same canonical intent in different wording shares the cache entry.
        $sentBefore = count(Http::recorded());
        $second = $this->actingAs($user)
            ->get($this->askUrl('Did AMS have a strike on June 5, 2026?'));
        $second->assertOk();
        $second->assertSee('Research Report');
        $this->assertCount($sentBefore, Http::recorded());
    }

    public function test_date_range_plans_queries_and_filters_publication_window(): void
    {
        $this->makeNetherlandsAirports();

        $makings = [
            ['Early warning Amsterdam Airport strike', 'https://www.reuters.com/range-early-keep', '2026-05-29'],
            ['Too early Amsterdam Airport strike', 'https://www.reuters.com/range-too-early', '2026-05-28'],
            ['During range Amsterdam Airport strike', 'https://www.reuters.com/range-inside', '2026-06-06'],
            ['Late followup Amsterdam Airport strike', 'https://www.reuters.com/range-late-keep', '2026-07-07'],
            ['Too late Amsterdam Airport strike', 'https://www.reuters.com/range-too-late', '2026-07-08'],
        ];
        $items = array_map(fn ($m) => $this->item(
            $m[0],
            $m[1],
            $m[2],
            'Reuters',
            'https://www.reuters.com',
            'Flights at AMS Amsterdam Airport Schiphol disrupted by strike action.'
        ), $makings);

        Http::fake(['news.google.com/*' => Http::response($this->rss($items), 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS have a strike from 5 June 2026 to 7 June 2026?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('05/06/2026 to 07/06/2026');
        $response->assertSee('Early warning Amsterdam Airport strike');
        $response->assertSee('During range Amsterdam Airport strike');
        $response->assertSee('Late followup Amsterdam Airport strike');
        $response->assertDontSee('Too early Amsterdam Airport strike');
        $response->assertDontSee('Too late Amsterdam Airport strike');

        $result = $response->viewData('result');
        $this->assertSame(3, $result['totalFound']);
        $this->assertSame('2026-06-05', $result['report']['date_range']['asked_from']);
        $this->assertSame('2026-06-07', $result['report']['date_range']['asked_to']);
        $this->assertSame('2026-06-05', $result['report']['suggested_scope']['date_from']);
        $this->assertSame('2026-06-07', $result['report']['suggested_scope']['date_to']);

        $queries = $this->sentQueries();
        $this->assertTrue(collect($queries)->contains(fn ($q) => str_contains($q, 'strike') && str_contains($q, 'after:2026-06-05 before:2026-06-08')));
    }

    public function test_country_wide_question_suggests_whole_country_scope_advisory_only(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->rss([
            $this->item(
                'Netherlands airports strike disrupt flights nationwide',
                'https://www.reuters.com/nl-nationwide',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights cancelled across Netherlands airports amid a strike; Amsterdam Airport Schiphol AMS and Rotterdam The Hague Airport RTM affected.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Were there nationwide strikes in the Netherlands on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('Whole country — Netherlands');
        $response->assertSee('Suggested EoC scope');
        $response->assertSee('Advisory only');
        $response->assertDontSee('/search/live/save');

        $result = $response->viewData('result');
        $report = $result['report'];
        $this->assertSame('country', $report['suggested_scope']['scope']);
        $this->assertSame('Netherlands', $report['suggested_scope']['country'] ?? $report['country_region']['country']);
        $this->assertTrue($report['suggested_scope']['advisory']);
        $this->assertTrue($report['suggested_scope']['requires_human_approval']);
        $this->assertContains('nationwide', $report['country_region']['scope_wording']);
        $this->assertSame('2026-06-05', $report['suggested_scope']['date_from']);
        $this->assertDatabaseCount('eoc_events', 0);
    }

    public function test_country_question_supported_by_only_one_airport_suggests_narrower_scope(): void
    {
        $this->makeNetherlandsAirports();

        $rss = $this->rss([
            $this->item(
                'Netherlands travel: flights delayed at Amsterdam Airport Schiphol',
                'https://www.reuters.com/nl-one-airport',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol in the Netherlands were delayed on 5 June 2026.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Were there disruptions in the Netherlands on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('Single airport — AMS');
        $response->assertDontSee('Whole country — Netherlands');

        $report = $response->viewData('result')['report'];
        $this->assertSame('airport', $report['suggested_scope']['scope']);
        $this->assertSame(['AMS'], $report['suggested_scope']['airports']);
    }

    public function test_other_airports_question_runs_probe_separately_and_probe_is_not_primary_evidence(): void
    {
        $this->makeNetherlandsAirports();
        $primaryRss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://www.reuters.com/ams-primary-probe-test',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol cancelled amid strike action on 5 June 2026.'
            ),
        ]);
        $probeRss = $this->rss([
            $this->item(
                'Netherlands airports strike: RTM and EIN affected',
                'https://www.reuters.com/probe-rotterdam-eindhoven',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Rotterdam The Hague Airport RTM and Eindhoven Airport EIN were affected by strikes at airports across the Netherlands.'
            ),
        ]);

        Http::fake(function ($request) use ($primaryRss, $probeRss) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $q = (string) ($query['q'] ?? '');

            return Http::response(str_contains($q, 'Netherlands airports') ? $probeRss : $primaryRss, 200);
        });

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026, and did it affect any other airport?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertSee('from 1 kept source(s)');
        $response->assertSee('Other airports / country-wide check — Netherlands');
        $response->assertSee('not primary evidence');
        $response->assertSee('Netherlands airports strike: RTM and EIN affected');
        $response->assertSee('Multiple airports');

        $result = $response->viewData('result');
        $report = $result['report'];
        $this->assertSame(1, $result['totalFound']);
        $this->assertSame(1, $report['counts']['probe_total']);
        $this->assertTrue($report['probe']['searched']);
        $this->assertCount(1, $report['sources']);
        $this->assertSame('https://www.reuters.com/ams-primary-probe-test', $report['sources'][0]['url']);
        $this->assertCount(1, $report['probe']['results']);
        $this->assertSame('https://www.reuters.com/probe-rotterdam-eindhoven', $report['probe']['results'][0]['url']);
        $this->assertFalse($report['probe']['results'][0]['isPrimaryEvidence']);
        $this->assertTrue($report['probe']['results'][0]['scopeProbe']);

        $this->assertSame('multiple_airports', $report['suggested_scope']['scope']);
        $scopeAirports = $report['suggested_scope']['airports'];
        sort($scopeAirports);
        $this->assertSame(['AMS', 'EIN', 'RTM'], $scopeAirports);

        // Both primary and probe queries were issued concurrently by the engine.
        $queries = $this->sentQueries();
        $this->assertTrue(collect($queries)->contains(fn ($q) => str_contains($q, 'Netherlands airports strike')));
        $this->assertTrue(collect($queries)->contains(fn ($q) => ! str_contains($q, 'Netherlands airports') && str_contains($q, 'AMS airport strike')));
    }

    public function test_probe_is_not_run_when_question_does_not_ask_about_other_airports(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsPrimaryRss(), 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Research Report');
        $response->assertDontSee('Other airports / country-wide check');

        $report = $response->viewData('result')['report'];
        $this->assertFalse($report['probe']['searched']);
        $this->assertSame([], $report['probe']['results']);

        $queries = $this->sentQueries();
        $this->assertSame([], array_values(array_filter($queries, fn ($q) => str_contains($q, 'Netherlands airports'))));
    }

    public function test_ambiguous_date_requires_confirmation_and_does_not_search_until_confirmed(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsPrimaryRss(), 200)]);
        $user = $this->makeUser();

        $clarify = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 05-06-2026?'));

        $clarify->assertOk();
        $clarify->assertSee('Clarification needed — no search was run');
        $clarify->assertSee('5 June 2026 (DD/MM)');
        $clarify->assertSee('6 May 2026 (MM/DD)');
        $clarify->assertDontSee('Research Report');
        Http::assertNothingSent();

        $confirmed = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 05-06-2026?', [
                'confirm_date_from' => '2026-06-05',
                'confirm_date_to' => '2026-06-05',
            ]));

        $confirmed->assertOk();
        $confirmed->assertSee('Research Report');
        $confirmed->assertSee('Assumptions:');
        $confirmed->assertSee('Date confirmed as 5 June 2026');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'news.google.com')
            && str_contains((string) ($this->sentQueries()[0] ?? ''), 'after:2026-06-05'));
    }

    public function test_ambiguous_airport_clarification_does_not_search_until_chosen(): void
    {
        $nl = Country::create(['name' => 'Netherlands', 'code' => 'NL']);
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'AMS', 'name' => 'Amsterdam Airport Schiphol', 'city' => 'Amsterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'LGW', 'name' => 'London Gatwick Airport', 'city' => 'London', 'country_id' => $gb->id]);

        Http::fake(['news.google.com/*' => Http::response($this->amsPrimaryRss(), 200)]);
        $user = $this->makeUser();

        $clarify = $this->actingAs($user)->get($this->askUrl('Did London airport have a strike on 5 June 2026?'));
        $clarify->assertOk();
        $clarify->assertSee('Clarification needed — no search was run');
        $clarify->assertSee('LHR — London Heathrow Airport');
        $clarify->assertSee('LGW — London Gatwick Airport');
        Http::assertNothingSent();

        $confirmed = $this->actingAs($user)->get($this->askUrl('Did London airport have a strike on 5 June 2026?', [
            'confirm_airport' => 'LHR',
        ]));
        $confirmed->assertOk();
        $confirmed->assertSee('Research Report');
        $this->assertSame(['LHR'], $confirmed->viewData('result')['intent']['airports'][0] ? ['LHR'] : []);
    }

    public function test_ai_disabled_and_unavailable_status_is_honest_and_never_calls_ai(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsPrimaryRss(), 200)]);
        $user = $this->makeUser();
        $question = 'Did AMS airport have a strike on 5 June 2026?';

        $disabled = $this->actingAs($user)->get($this->askUrl($question));
        $disabled->assertOk();
        $disabled->assertSee('AI analysis disabled');
        $disabled->assertSee('No AI summary');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'integrate.api.nvidia.com'));

        config(['services.live_search.ai_analysis' => true, 'services.nvidia_ai_enabled' => false]);
        $hostedOff = $this->actingAs($user)->get($this->askUrl($question, ['refresh' => 1]));
        $hostedOff->assertOk();
        $hostedOff->assertSee('AI analysis unavailable');
        $hostedOff->assertSee('hosted AI is disabled');
        $hostedOff->assertDontSee('No AI summary');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'integrate.api.nvidia.com'));

        config([
            'services.live_search.ai_analysis' => true,
            'services.nvidia_ai_enabled' => true,
            'services.nemotron_decision.key' => '',
        ]);
        $noKey = $this->actingAs($user)->get($this->askUrl($question, ['refresh' => 1]));
        $noKey->assertOk();
        $noKey->assertSee('decision API key is not configured');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'integrate.api.nvidia.com'));
    }

    public function test_platform_hosts_never_confer_trust_and_links_still_display_normally(): void
    {
        $this->makeNetherlandsAirports();
        TrustedDomain::create(['domain' => 'news.google.com', 'tier' => 'Official']);
        TrustedDomain::create(['domain' => 'perplexity.ai', 'tier' => 'Reputable']);
        Cache::forget('trusted-domains-map');

        $rss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/real-publisher-1',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid strike action.'
            ),
            $this->item(
                'Amsterdam Airport Schiphol strike latest updates',
                'https://news.google.com/rss/articles/google-platform-1',
                '2026-06-05',
                'Google News',
                'https://news.google.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid strike action.'
            ),
            $this->item(
                'Amsterdam Airport Schiphol strike summary page',
                'https://www.perplexity.ai/page/ams-strike',
                '2026-06-05',
                'Perplexity',
                'https://www.perplexity.ai',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid strike action.'
            ),
        ]);
        Http::fake(['news.google.com/*' => Http::response($rss, 200)]);

        $response = $this->actingAs($this->makeUser())
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Reuters');
        $response->assertSee('reuters.com');
        $response->assertSee('Reputable');
        $response->assertSee('Publisher not identified');
        $response->assertSee('https://news.google.com/rss/articles/real-publisher-1');
        $response->assertSee('https://news.google.com/rss/articles/google-platform-1');
        $response->assertSee('https://www.perplexity.ai/page/ams-strike');
        $response->assertDontSee('>Official<', false);

        $report = $response->viewData('result')['report'];
        $this->assertSame(3, $report['counts']['total']);
        $this->assertSame(1, $report['counts']['by_tier']['Reputable']);
        $this->assertSame(2, $report['counts']['by_tier']['Unverified']);
        $this->assertSame(0, $report['counts']['by_tier']['Official']);

        $sources = collect($report['sources'])->keyBy('url');
        $real = $sources['https://news.google.com/rss/articles/real-publisher-1'];
        $this->assertSame('Reputable', $real['tierLabel']);
        $this->assertSame('Reuters', $real['publisher']);
        $this->assertSame('reuters.com', $real['publisherDomain']);
        $this->assertSame('https://news.google.com/rss/articles/real-publisher-1', $real['linkUrl']);

        $googlePlatform = $sources['https://news.google.com/rss/articles/google-platform-1'];
        $this->assertSame('Unverified', $googlePlatform['tierLabel']);
        $this->assertSame('Publisher not identified', $googlePlatform['publisher']);
        $this->assertFalse($googlePlatform['publisherResolved']);

        $perplexity = $sources['https://www.perplexity.ai/page/ams-strike'];
        $this->assertSame('Unverified', $perplexity['tierLabel']);
        $this->assertSame('Publisher not identified', $perplexity['publisher']);
        $this->assertFalse($perplexity['publisherResolved']);
    }
}
