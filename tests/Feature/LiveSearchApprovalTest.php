<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use App\Services\Claims\ClaimAssessmentService;
use App\Services\Search\ReportTokenStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveSearchApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.searxng.url' => null]);
        config(['services.live_search.ai_analysis' => false]);
        // The array session driver keeps flash data in memory across test
        // requests; JSON session serialization would re-marshal the in-memory
        // error bag as empty (real persisted sessions round-trip correctly).
        config(['session.serialization' => 'php']);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        Http::preventStrayRequests();
    }

    private function makeUser(string $email = 'approver@example.com'): User
    {
        return User::create([
            'name' => 'Approver',
            'email' => $email,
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

    private function amsReutersRss(string $link = 'https://news.google.com/rss/articles/ams-approval'): string
    {
        return $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                $link,
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
        ]);
    }

    private function amsUnknownSourceRss(): string
    {
        return $this->rss([
            $this->item(
                'Airline staff strike halts flights at AMS Airport',
                'https://unknown-news.example/strike-1',
                '2026-06-05',
                'Unknown News',
                'https://unknown-news.example',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a staff strike on 5 June 2026.'
            ),
        ]);
    }

    private function amsTwoSourceRss(): string
    {
        return $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://news.google.com/rss/articles/ams-dup-1',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.'
            ),
            $this->item(
                'Schiphol strike grounds flights in Amsterdam',
                'https://news.google.com/rss/articles/ams-dup-2',
                '2026-06-05',
                'Associated Press',
                'https://apnews.com',
                'A strike at AMS Amsterdam Airport Schiphol grounded flights on 5 June 2026.'
            ),
        ]);
    }

    private function amsMultiAirportRss(): string
    {
        return $this->rss([
            $this->item(
                'Strike disruption at AMS Airport spreads to RTM and EIN',
                'https://www.reuters.com/ams-multi-strike',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike; Rotterdam The Hague Airport RTM and Eindhoven Airport EIN also reported disruption.'
            ),
        ]);
    }

    private function netherlandsNationwideRss(): string
    {
        return $this->rss([
            $this->item(
                'Netherlands airports strike disrupt flights nationwide',
                'https://www.reuters.com/nl-nationwide',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights cancelled across Netherlands airports amid a strike; Amsterdam Airport Schiphol AMS and Rotterdam The Hague Airport RTM affected.'
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchReport(User $user, string $question): array
    {
        $response = $this->actingAs($user)->get($this->askUrl($question));
        $response->assertOk();

        return $response->viewData('result');
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function approvalPayload(array $result, array $overrides = []): array
    {
        $source = $result['report']['sources'][0] ?? [];

        return array_merge([
            'report_token' => $result['report_token'] ?? '',
            'reviewed' => '1',
            'dates_confirmed' => 'accepted',
            'source_url' => $source['url'] ?? '',
            'event_type' => 'airline_strike',
            'description' => 'Human-reviewed description',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
            'scope' => 'airport',
            'airports' => [$result['report']['suggested_scope']['airports'][0] ?? 'AMS'],
        ], $overrides);
    }

    private function makeClaim(string $dep, string $arr, string $date, string $internalId = 'CLM-APPROVAL-1'): Claim
    {
        $claim = Claim::create([
            'internal_id' => $internalId,
            'booking_ref' => 'BK-'.$internalId,
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'KL1234',
            'airline_name' => 'KLM',
            'dep_airport' => $dep,
            'arr_airport' => $arr,
            'dep_date' => $date,
            'delay_minutes' => 240,
        ]);

        return $claim;
    }

    public function test_question_report_issues_short_lived_token_and_creates_no_eoc_or_audit(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $response->assertSee('Review and add to EoC');
        $response->assertSee('I reviewed the linked sources.');
        $response->assertSee('name="dates_confirmed"', false);
        $response->assertSee('value="accepted"', false);
        $response->assertSee('I confirm the event start/end dates above are the event dates I reviewed');
        $response->assertSee('Country scope warning');
        $response->assertSee('Suggested EoC scope');
        $response->assertSee('Advisory only');
        $response->assertDontSee('/search/live/save');
        $response->assertDontSee('Add as Unverified Lead');

        $result = $response->viewData('result');
        $token = $result['report_token'] ?? null;
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        $store = app(ReportTokenStore::class);
        $tokenData = $store->get($token);
        $this->assertNotNull($tokenData);
        $this->assertSame($user->id, $tokenData['user_id']);
        $this->assertSame('airport', $tokenData['suggested_scope']['scope']);
        $this->assertSame('NL', $tokenData['country_code']);
        $this->assertSame('Netherlands', $tokenData['country_name']);
        $this->assertSame(60, $store->ttlMinutes());
        $this->assertCount(1, $tokenData['sources']);
        $this->assertSame('https://news.google.com/rss/articles/ams-approval', $tokenData['sources'][0]['url']);
        $this->assertSame('reuters.com', $tokenData['sources'][0]['publisherDomain']);
        $this->assertContains('AMS', $tokenData['candidate_airport_codes']);

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_report_without_kept_sources_has_no_approval_token_or_form(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->rss([]), 200)]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)
            ->get($this->askUrl('Did AMS airport have a strike on 5 June 2026?'));

        $response->assertOk();
        $result = $response->viewData('result');
        $this->assertIsArray($result['report']);
        $this->assertSame([], $result['report']['sources']);
        $this->assertArrayNotHasKey('report_token', $result);
        $this->assertArrayNotHasKey('approval', $result);
        $response->assertDontSee('Review and add to EoC');
        $response->assertDontSee('Approve and Add to EoC Database');

        $this->assertDatabaseCount('eoc_events', 0);
    }

    public function test_approval_without_reviewed_confirmation_is_rejected(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $payload = $this->approvalPayload($result);
        unset($payload['reviewed']);

        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertSessionHasErrors('reviewed');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
        // A rejected submission does not burn the token.
        $this->assertNotNull(app(ReportTokenStore::class)->get($result['report_token']));
    }

    public function test_approval_without_dates_confirmation_is_rejected(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $missing = $this->approvalPayload($result);
        unset($missing['dates_confirmed']);
        $this->actingAs($user)
            ->post('/search/live/approve', $missing)
            ->assertSessionHasErrors('dates_confirmed');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, ['dates_confirmed' => '1']))
            ->assertSessionHasErrors('dates_confirmed');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
        // A rejected submission does not burn the token.
        $this->assertNotNull(app(ReportTokenStore::class)->get($result['report_token']));

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result))
            ->assertRedirect(route('search.live'));
        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_approval_without_token_or_with_unknown_token_is_rejected(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $withoutToken = $this->approvalPayload($result);
        unset($withoutToken['report_token']);
        $this->actingAs($user)
            ->post('/search/live/approve', $withoutToken)
            ->assertSessionHasErrors('report_token');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, ['report_token' => 'not-a-token']))
            ->assertSessionHasErrors('report_token');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, ['report_token' => str_repeat('a', 64)]))
            ->assertSessionHasErrors('report_token');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_approval_rejects_source_outside_the_report_token(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'source_url' => 'https://unknown-news.example/not-in-report',
            ]))
            ->assertSessionHasErrors('source_url');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_probe_sources_are_not_in_the_approval_token(): void
    {
        $this->makeNetherlandsAirports();
        $primaryRss = $this->rss([
            $this->item(
                'Amsterdam Schiphol Airport strike disrupts flights',
                'https://www.reuters.com/ams-primary-probe-approval',
                '2026-06-05',
                'Reuters',
                'https://www.reuters.com',
                'Flights at AMS Amsterdam Airport Schiphol cancelled amid strike action on 5 June 2026.'
            ),
        ]);
        $probeRss = $this->rss([
            $this->item(
                'Netherlands airports strike: RTM and EIN affected',
                'https://www.reuters.com/probe-rotterdam-eindhoven-approval',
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
        $user = $this->makeUser();

        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026, and did it affect any other airport?');
        $this->assertSame('multiple_airports', $result['report']['suggested_scope']['scope']);
        $this->assertCount(1, $result['report']['probe']['results']);
        $probeUrl = $result['report']['probe']['results'][0]['url'];

        $tokenData = app(ReportTokenStore::class)->get($result['report_token']);
        $this->assertCount(1, $tokenData['sources']);
        $this->assertSame('https://www.reuters.com/ams-primary-probe-approval', $tokenData['sources'][0]['url']);
        $this->assertNotContains($probeUrl, array_column($tokenData['sources'], 'url'));

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'source_url' => $probeUrl,
                'scope' => 'multiple_airports',
                'airports' => ['AMS', 'RTM', 'EIN'],
            ]))
            ->assertSessionHasErrors('source_url');

        $this->assertDatabaseCount('eoc_events', 0);
    }

    public function test_approval_token_is_bound_to_the_user_who_ran_the_report(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $owner = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $result = $this->fetchReport($owner, 'Did AMS airport have a strike on 5 June 2026?');

        $this->actingAs($other)
            ->post('/search/live/approve', $this->approvalPayload($result))
            ->assertSessionHasErrors('report_token');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_approval_validates_scope_airports_and_dates(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'scope' => 'airport',
                'airports' => ['AMS', 'RTM'],
            ]))
            ->assertSessionHasErrors('airports');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'scope' => 'airport',
                'airports' => ['LHR'],
            ]))
            ->assertSessionHasErrors('airports');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'scope' => 'multiple_airports',
                'airports' => ['AMS'],
            ]))
            ->assertSessionHasErrors('airports');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'scope' => 'global',
            ]))
            ->assertSessionHasErrors('scope');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'start_date' => '2026-06-06',
                'end_date' => '2026-06-05',
            ]))
            ->assertSessionHasErrors('end_date');

        $missingStart = $this->approvalPayload($result);
        unset($missingStart['start_date']);
        $this->actingAs($user)
            ->post('/search/live/approve', $missingStart)
            ->assertSessionHasErrors('start_date');

        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_single_airport_approval_creates_verified_event_ignores_tampered_tier_and_audits_once(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $sourceUrl = $result['report']['sources'][0]['url'];
        $ams = Airport::where('iata_code', 'AMS')->firstOrFail();

        $payload = $this->approvalPayload($result, [
            'event_type' => 'airline_strike',
            'description' => 'Edited: AMS strike confirmed by human reviewer',
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-06',
            'scope' => 'airport',
            'airports' => ['AMS'],
            // Client-supplied trust fields must be ignored.
            'tier_label' => 'Official',
            'domain' => 'schiphol.nl',
            'grade' => 'official_record',
            'is_verified' => '1',
            'publisher' => 'Fake Publisher',
            'source_name' => 'Fake Publisher',
        ]);

        $response = $this->actingAs($user)->post('/search/live/approve', $payload);
        $response->assertRedirect(route('search.live'));
        $response->assertSessionHas('success');

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('airline_strike', $event->event_type);
        $this->assertSame('Edited: AMS strike confirmed by human reviewer', $event->description);
        $this->assertSame('2026-06-05', $event->start_date->format('Y-m-d'));
        $this->assertSame('2026-06-06', $event->end_date->format('Y-m-d'));
        $this->assertSame('airport', $event->scope);
        $this->assertSame($ams->id, $event->airport_id);
        $this->assertNull($event->country_id);
        $this->assertNull($event->affected_airports);
        $this->assertSame($sourceUrl, $event->source_url);
        $this->assertSame('Reuters', $event->source_name);
        // Reuters is Reputable — tampered Official/domain did not upgrade it.
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'reuters.com', 'tier' => 'Reputable']);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'schiphol.nl']);

        $this->assertDatabaseCount('audit_log', 1);
        $audit = AuditLog::firstOrFail();
        $this->assertSame($user->id, $audit->user_id);
        $this->assertSame('create_eoc_from_live_search_approval', $audit->action);
        $this->assertSame('EocEvent', $audit->resource_type);
        $this->assertSame($event->id, $audit->resource_id);
        $this->assertSame('reputable_reporting', $audit->details['grade']);
        $this->assertTrue($audit->details['is_verified']);
        $this->assertSame('airport', $audit->details['requested_scope']);

        // The token is single-use: replaying it is rejected and creates nothing.
        $this->assertNull(app(ReportTokenStore::class)->get($result['report_token']));
        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertSessionHasErrors('report_token');
        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_multiple_airports_approval_creates_airport_scope_event_with_affected_airports(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsMultiAirportRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->assertSame('multiple_airports', $result['report']['suggested_scope']['scope']);
        $this->assertSame(['AMS', 'EIN', 'RTM'], collect($result['report']['suggested_scope']['airports'])->sort()->values()->all());

        $ams = Airport::where('iata_code', 'AMS')->firstOrFail();

        $response = $this->actingAs($user)->post('/search/live/approve', $this->approvalPayload($result, [
            'scope' => 'multiple_airports',
            'airports' => ['AMS', 'RTM', 'EIN'],
            'start_date' => '2026-06-05',
            'end_date' => '2026-06-05',
        ]));
        $response->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('airport', $event->scope);
        $this->assertSame($ams->id, $event->airport_id);
        $this->assertNull($event->country_id);
        $this->assertEqualsCanonicalizing(['AMS', 'RTM', 'EIN'], $event->affected_airports);
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
        $this->assertDatabaseCount('audit_log', 1);
        $this->assertSame(['AMS', 'EIN', 'RTM'], AuditLog::firstOrFail()->details['airports']);
    }

    public function test_country_approval_requires_acknowledgement_and_stores_country_scope(): void
    {
        $nl = $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->netherlandsNationwideRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Were there nationwide strikes in the Netherlands on 5 June 2026?');
        $this->assertSame('country', $result['report']['suggested_scope']['scope']);

        $payload = $this->approvalPayload($result, [
            'scope' => 'country',
            'airports' => ['AMS'],
        ]);

        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertSessionHasErrors('country_scope_ack');
        $this->assertDatabaseCount('eoc_events', 0);
        $this->assertDatabaseCount('audit_log', 0);

        $payload['country_scope_ack'] = '1';
        $response = $this->actingAs($user)->post('/search/live/approve', $payload);
        $response->assertRedirect(route('search.live'));
        $response->assertSessionHas('success');

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('country', $event->scope);
        $this->assertSame($nl->id, $event->country_id);
        $this->assertNull($event->airport_id);
        $this->assertSame(['AMS'], $event->affected_airports);
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_tampered_tier_and_domain_cannot_upgrade_unverified_source(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsUnknownSourceRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->assertSame('Unverified', $result['report']['sources'][0]['tierLabel']);
        $this->assertSame(1, $result['report']['counts']['by_tier']['Unverified']);

        $response = $this->actingAs($user)->post('/search/live/approve', $this->approvalPayload($result, [
            'scope' => 'airport',
            'airports' => ['AMS'],
            'tier_label' => 'Official',
            'domain' => 'reuters.com',
            'grade' => 'official_record',
            'is_verified' => '1',
            'publisher' => 'Reuters',
            'source_name' => 'Reuters',
        ]));
        $response->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $event = EocEvent::firstOrFail();
        $this->assertSame('unknown-news.example', parse_url($event->source_url, PHP_URL_HOST));
        $this->assertSame('unverified_lead', $event->grade);
        $this->assertFalse($event->is_verified);
        $this->assertSame('Unknown News', $event->source_name);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'unknown-news.example']);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'reuters.com']);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_approved_unverified_lead_never_rejects_a_claim(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsUnknownSourceRss(), 200)]);
        $user = $this->makeUser();
        $claim = $this->makeClaim('AMS', 'RTM', '2026-06-05');
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, ['scope' => 'airport', 'airports' => ['AMS']]))
            ->assertRedirect(route('search.live'));

        $event = EocEvent::firstOrFail();
        $this->assertSame('unverified_lead', $event->grade);
        $this->assertFalse($event->is_verified);

        $assessment = app(ClaimAssessmentService::class)->assess($claim);
        $this->assertSame('no_eoc', $assessment['booking_status']);
        $this->assertSame('Pursue', $assessment['recommendation']);
        $this->assertNull($claim->legs()->first()->fresh()->eoc_event_id);
        $this->assertSame('Pursue', $claim->fresh()->eoc_recommendation);
    }

    public function test_approved_verified_event_rejects_matching_claim_and_respects_event_dates(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $matchingClaim = $this->makeClaim('AMS', 'RTM', '2026-06-05', 'CLM-APPROVAL-MATCH');
        $otherDateClaim = $this->makeClaim('AMS', 'RTM', '2026-06-06', 'CLM-APPROVAL-OTHER');
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'scope' => 'airport',
                'airports' => ['AMS'],
                'start_date' => '2026-06-05',
                'end_date' => '2026-06-05',
            ]))
            ->assertRedirect(route('search.live'));

        $event = EocEvent::firstOrFail();
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertTrue($event->is_verified);

        $service = app(ClaimAssessmentService::class);
        $matched = $service->assess($matchingClaim);
        $this->assertSame('eoc_confirmed', $matched['booking_status']);
        $this->assertSame('Recommend Closure', $matched['recommendation']);
        $this->assertSame($event->id, $matchingClaim->legs()->first()->fresh()->eoc_event_id);
        $this->assertSame('eoc_confirmed', $matchingClaim->fresh()->eoc_status);

        $outside = $service->assess($otherDateClaim);
        $this->assertSame('no_eoc', $outside['booking_status']);
        $this->assertSame('Pursue', $outside['recommendation']);
        $this->assertNull($otherDateClaim->legs()->first()->fresh()->eoc_event_id);
    }

    public function test_missing_reviewed_restores_same_report_token_and_old_input_then_corrected_approval_saves_once(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $token = $result['report_token'];
        $sentBeforeRestore = count(Http::recorded());

        $payload = $this->approvalPayload($result, [
            'description' => 'Edits preserved by restore',
            'event_type' => 'airport_closure',
        ]);
        unset($payload['reviewed']);

        $failed = $this->actingAs($user)->post('/search/live/approve', $payload);
        $failed->assertSessionHasErrors('reviewed');
        $failed->assertRedirect(route('search.live'));

        $old = session('_old_input');
        $this->assertSame('Edits preserved by restore', $old['description']);
        $this->assertSame('airport_closure', $old['event_type']);
        $this->assertSame('accepted', $old['dates_confirmed']);
        $this->assertArrayNotHasKey('report_token', $old);
        $this->assertArrayNotHasKey('tier_label', $old);
        $this->assertArrayNotHasKey('grade', $old);
        $this->assertArrayNotHasKey('domain', $old);
        $this->assertArrayNotHasKey('is_verified', $old);

        // The report was rehydrated from the token, not re-searched.
        $restored = $this->actingAs($user)->get(route('search.live'));
        $restored->assertOk();
        $restored->assertSee('Research Report');
        $restored->assertSee('The approval could not be saved');
        $restored->assertSee('Edits preserved by restore');
        $restored->assertSee('I reviewed the linked sources.');
        $restored->assertSee($token, false);

        $restoredResult = $restored->viewData('result');
        $this->assertSame($token, $restoredResult['report_token']);
        $this->assertSame('AMS', $restoredResult['report']['suggested_scope']['airports'][0]);
        // The report was rehydrated from the token, not re-searched.
        Http::assertSentCount($sentBeforeRestore);

        $payload['reviewed'] = '1';
        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertSame('airport_closure', EocEvent::firstOrFail()->event_type);
        $this->assertDatabaseCount('audit_log', 1);
        $this->assertNull(app(ReportTokenStore::class)->get($token));
    }

    public function test_country_ack_failure_restores_same_report_and_acknowledged_retry_saves_once(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->netherlandsNationwideRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Were there nationwide strikes in the Netherlands on 5 June 2026?');
        $token = $result['report_token'];
        $sentBeforeRestore = count(Http::recorded());

        $payload = $this->approvalPayload($result, [
            'scope' => 'country',
            'airports' => ['AMS'],
        ]);

        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertSessionHasErrors('country_scope_ack')
            ->assertRedirect(route('search.live'));

        $this->assertSame('country', session('_old_input')['scope']);

        $restored = $this->actingAs($user)->get(route('search.live'));
        $restored->assertOk();
        $restored->assertSee('Research Report');
        $restored->assertSee('Acknowledge that whole-country scope covers all airports in Netherlands.');
        $restored->assertSee('name="scope" value="country" checked', false);
        $this->assertSame($token, $restored->viewData('result')['report_token']);
        Http::assertSentCount($sentBeforeRestore);

        $payload['country_scope_ack'] = '1';
        $this->actingAs($user)
            ->post('/search/live/approve', $payload)
            ->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertSame('country', EocEvent::firstOrFail()->scope);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_invalid_source_scope_and_date_restore_the_same_report_and_token(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $token = $result['report_token'];
        $sentBeforeRestore = count(Http::recorded());

        $invalidPayloads = [
            'source_url' => $this->approvalPayload($result, ['source_url' => 'https://unknown-news.example/not-in-report']),
            'scope' => $this->approvalPayload($result, ['scope' => 'global']),
            'end_date' => $this->approvalPayload($result, ['start_date' => '2026-06-06', 'end_date' => '2026-06-05']),
        ];

        foreach ($invalidPayloads as $errorKey => $payload) {
            $this->actingAs($user)
                ->post('/search/live/approve', $payload)
                ->assertSessionHasErrors($errorKey)
                ->assertRedirect(route('search.live'));

            $restored = $this->actingAs($user)->get(route('search.live'));
            $restored->assertOk();
            $restored->assertSee('Research Report');
            $restored->assertSee('The approval could not be saved');
            $this->assertSame($token, $restored->viewData('result')['report_token']);
            $this->assertNotNull(app(ReportTokenStore::class)->get($token));
        }

        // No search was re-run during any restore.
        Http::assertSentCount($sentBeforeRestore);

        // A corrected submission with the restored token still creates one event.
        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result))
            ->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertDatabaseCount('audit_log', 1);
        $this->assertNull(app(ReportTokenStore::class)->get($token));
    }

    public function test_expired_or_consumed_token_does_not_restore_the_report(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $consumedToken = $result['report_token'];

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result))
            ->assertRedirect(route('search.live'));
        $this->assertNull(app(ReportTokenStore::class)->get($consumedToken));

        $replay = $this->approvalPayload($result);
        unset($replay['reviewed']);
        $this->actingAs($user)
            ->post('/search/live/approve', $replay)
            ->assertSessionHasErrors('reviewed');

        $afterConsumed = $this->actingAs($user)->get(route('search.live'));
        $afterConsumed->assertOk();
        $afterConsumed->assertDontSee('Research Report');
        $afterConsumed->assertDontSee('Review and add to EoC');

        // Expired (forgotten) token behaves the same way.
        $fresh = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $expiredToken = $fresh['report_token'];
        app(ReportTokenStore::class)->forget($expiredToken);

        $expired = $this->approvalPayload($fresh);
        unset($expired['reviewed']);
        $this->actingAs($user)
            ->post('/search/live/approve', $expired)
            ->assertSessionHasErrors('reviewed');

        $afterExpired = $this->actingAs($user)->get(route('search.live'));
        $afterExpired->assertOk();
        $afterExpired->assertDontSee('Research Report');
        $afterExpired->assertDontSee('Review and add to EoC');

        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertDatabaseCount('audit_log', 1);
    }

    public function test_duplicate_source_keeps_token_valid_and_allows_another_source(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsTwoSourceRss(), 200)]);
        $user = $this->makeUser();
        $result = $this->fetchReport($user, 'Did AMS airport have a strike on 5 June 2026?');
        $token = $result['report_token'];
        $this->assertCount(2, $result['report']['sources']);

        $first = $result['report']['sources'][0];
        $second = $result['report']['sources'][1];
        EocEvent::create([
            'event_type' => 'airline_strike',
            'description' => 'Already stored source',
            'start_date' => '2026-06-05',
            'scope' => 'airport',
            'source_url' => $first['url'],
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'source_url' => $first['url'],
                'airports' => ['AMS'],
            ]))
            ->assertRedirect(route('search.live'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('eoc_events', 1);
        $this->assertDatabaseCount('audit_log', 0);
        $this->assertNotNull(app(ReportTokenStore::class)->get($token));

        $restored = $this->actingAs($user)->get(route('search.live'));
        $restored->assertOk();
        $restored->assertSee('Research Report');
        $restored->assertSee('This source is already in the EoC database');
        $this->assertSame($token, $restored->viewData('result')['report_token']);

        $this->actingAs($user)
            ->post('/search/live/approve', $this->approvalPayload($result, [
                'source_url' => $second['url'],
                'airports' => ['AMS'],
            ]))
            ->assertRedirect(route('search.live'));

        $this->assertDatabaseCount('eoc_events', 2);
        $this->assertDatabaseCount('audit_log', 1);
        $this->assertNull(app(ReportTokenStore::class)->get($token));
    }

    public function test_restore_is_bound_to_the_user_who_ran_the_report(): void
    {
        $this->makeNetherlandsAirports();
        Http::fake(['news.google.com/*' => Http::response($this->amsReutersRss(), 200)]);
        $owner = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $result = $this->fetchReport($owner, 'Did AMS airport have a strike on 5 June 2026?');
        $token = $result['report_token'];

        $payload = $this->approvalPayload($result);
        unset($payload['reviewed']);
        $this->actingAs($other)
            ->post('/search/live/approve', $payload)
            ->assertSessionHasErrors('reviewed');

        $otherView = $this->actingAs($other)->get(route('search.live'));
        $otherView->assertOk();
        $otherView->assertDontSee('Research Report');
        $this->assertNotNull(app(ReportTokenStore::class)->get($token));

        $payload['reviewed'] = '1';
        $this->actingAs($owner)
            ->post('/search/live/approve', $payload)
            ->assertRedirect(route('search.live'));
        $this->assertDatabaseCount('eoc_events', 1);
    }
}
