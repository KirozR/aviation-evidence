<?php

namespace Tests\Feature;

use App\Models\CourtDecision;
use App\Models\CourtSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CourtDecisionSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.searxng.url' => null]);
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

    public function test_court_decision_search_page_loads(): void
    {
        $user = $this->makeUser('court-search@example.com');

        $this->actingAs($user)
            ->get('/search/cases')
            ->assertOk()
            ->assertSee('Court Decisions')
            ->assertSee('AI Search');
    }

    public function test_court_decision_search_with_query_displays_results(): void
    {
        $user = $this->makeUser('court-search-query@example.com');

        CourtDecision::create([
            'case_name' => 'Test EC261 Judgment',
            'citation' => '[2026] TEST 1',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-15',
            'principle' => 'Delayed flights require compensation.',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->get('/search/cases?q=EC261')
            ->assertOk()
            ->assertSee('Test EC261 Judgment');
    }

    public function test_ai_search_fetches_live_results(): void
    {
        $user = $this->makeUser('ai-search@example.com');

        // Fake the Google News RSS response for site: query
        $googleRss = '<?xml version="1.0"?><rss version="2.0"><channel><item>
            <title>EC261 Judgment: Ryanair delayed flight compensation</title>
            <link>https://www.courts.gov.uk/ec261-judgment</link>
            <source url="https://www.courts.gov.uk">UK Courts</source>
            <description>Humanitarian judgment regarding EC261 compensation for delayed flights.</description>
        </item></channel></rss>';

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'is_court_decision' => ['type' => 'noul', 'noul' => 0.9],
                    'jurisdiction' => ['type' => 'choice', 'choice' => 'EC261'],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 3],
            ], 200),
        ]);

        $this->actingAs($user)
            ->get('/search/cases?q=compensation&live_search=1')
            ->assertOk()
            ->assertSee('Live Search Results')
            // The case title/source must link through to the actual case page.
            ->assertSee('href="https://www.courts.gov.uk/ec261-judgment"', false)
            // The save form must include every field store() requires,
            // otherwise clicking "Add to Database" always failed validation.
            ->assertSee('name="decision_date"', false)
            ->assertSee('name="principle"', false);
    }

    public function test_court_source_can_be_saved(): void
    {
        $user = $this->makeUser('court-source@example.com');

        $response = $this->actingAs($user)
            ->post('/search/cases/source', [
                'court_name' => 'UK Civil Aviation Tribunal',
                'jurisdiction' => 'UK261',
                'domain' => 'cat.cornwall.gov.uk',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('court_sources', [
            'court_name' => 'UK Civil Aviation Tribunal',
            'jurisdiction' => 'UK261',
            'domain' => 'cat.cornwall.gov.uk',
            'is_active' => true,
        ]);
    }

    public function test_court_decision_can_be_saved_from_search(): void
    {
        $user = $this->makeUser('save-decision@example.com');

        Http::fake([
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'is_court_decision' => ['type' => 'noul', 'noul' => 0.9],
                    'jurisdiction' => ['type' => 'choice', 'choice' => 'EC261'],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)
            ->post('/search/cases', [
                'case_name' => 'Test Judgment from Courts.gov',
                'court' => 'Test Court',
                'jurisdiction' => 'EC261',
                'decision_date' => '2026-03-15',
                'principle' => 'Compensation must be paid within 30 days.',
                'source_url' => 'https://www.example.gov/judgment-1',
                'source_name' => 'Example Court',
                'document_url' => 'https://www.example.gov/judgment-1.pdf',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('court_decisions', [
            'case_name' => 'Test Judgment from Courts.gov',
            'source_url' => 'https://www.example.gov/judgment-1',
            'is_verified' => false,
        ]);
    }

    public function test_duplicate_source_url_is_rejected(): void
    {
        $user = $this->makeUser('duplicate-test@example.com');

        CourtDecision::create([
            'case_name' => 'Existing Decision',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Test principle',
            'source_url' => 'https://www.example.gov/existing',
            'is_verified' => true,
        ]);

        $response = $this->actingAs($user)
            ->post('/search/cases', [
                'case_name' => 'Duplicate Decision',
                'court' => 'Test Court',
                'jurisdiction' => 'EC261',
                'decision_date' => '2026-03-15',
                'principle' => 'Another principle',
                'source_url' => 'https://www.example.gov/existing',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $this->assertDatabaseCount('court_decisions', 1);
    }

    public function test_active_court_sources_for_jurisdiction(): void
    {
        CourtSource::create([
            'court_name' => 'ECJ Court',
            'jurisdiction' => 'EC261',
            'domain' => 'curia.europa.eu',
            'is_active' => true,
        ]);

        CourtSource::create([
            'court_name' => 'UK Tribunal',
            'jurisdiction' => 'UK261',
            'domain' => 'tribunal.uk',
            'is_active' => true,
        ]);

        CourtSource::create([
            'court_name' => 'Inactive Court',
            'jurisdiction' => 'EC261',
            'domain' => 'inactive.example',
            'is_active' => false,
        ]);

        $ecSources = CourtSource::activeForJurisdiction('EC261');
        $this->assertCount(1, $ecSources);
        $this->assertEquals('ECJ Court', $ecSources->first()->court_name);

        $ukSources = CourtSource::activeForJurisdiction('UK261');
        $this->assertCount(1, $ukSources);

        $allSources = CourtSource::activeForJurisdiction(null);
        $this->assertCount(2, $allSources);
    }

    public function test_court_source_model_normalizes_domain(): void
    {
        $source = CourtSource::create([
            'court_name' => 'Test Court',
            'domain' => 'https://www.test-court.gov.uk',
            'is_active' => true,
        ]);

        $this->assertEquals('test-court.gov.uk', $source->getDomainForSearch());
    }

    public function test_jurisdiction_filter_works_correctly(): void
    {
        $user = $this->makeUser('jurisdiction-test@example.com');

        CourtDecision::create([
            'case_name' => 'EC261 Decision',
            'court' => 'ECJ',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-15',
            'principle' => 'Test',
            'is_verified' => true,
        ]);

        CourtDecision::create([
            'case_name' => 'UK261 Decision',
            'court' => 'UK Tribunal',
            'jurisdiction' => 'UK261',
            'decision_date' => '2026-02-20',
            'principle' => 'Test',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->get('/search/cases?jurisdiction=EC261')
            ->assertOk()
            ->assertSee('EC261 Decision')
            ->assertDontSee('UK261 Decision');
    }

    public function test_court_decision_form_validation(): void
    {
        $user = $this->makeUser('validation-test@example.com');

        // Missing required fields
        $this->actingAs($user)
            ->post('/search/cases', [])
            ->assertSessionHasErrors(['case_name', 'court', 'jurisdiction', 'decision_date', 'principle']);

        // Invalid jurisdiction
        $this->actingAs($user)
            ->post('/search/cases', [
                'case_name' => 'Test',
                'court' => 'Test Court',
                'jurisdiction' => 'INVALID',
                'decision_date' => '2026-01-01',
                'principle' => 'Test principle',
            ])
            ->assertSessionHasErrors(['jurisdiction']);
    }

    public function test_audit_log_records_court_decision_creation(): void
    {
        $user = $this->makeUser('audit-log-test@example.com');

        Http::fake([
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'is_court_decision' => ['type' => 'noul', 'noul' => 0.9],
                    'jurisdiction' => ['type' => 'choice', 'choice' => 'EC261'],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post('/search/cases', [
                'case_name' => 'Test Judgment',
                'court' => 'Test Court',
                'jurisdiction' => 'EC261',
                'decision_date' => '2026-03-15',
                'principle' => 'Test principle.',
                'source_url' => 'https://www.test.gov/judgment',
                'is_verified' => false,
            ]);

        $this->assertDatabaseHas('audit_log', [
            'user_id' => $user->id,
            'action' => 'create_court_decision_from_search',
            'resource_type' => 'CourtDecision',
        ]);
    }

    public function test_ai_search_bounds_external_calls_when_sources_return_nothing(): void
    {
        // Regression test for "Maximum execution time of 30 seconds exceeded":
        // the search must not fire one unbounded external call per registered
        // court source (plus fallbacks) inside a single web request.
        $user = $this->makeUser('bounded@example.com');

        foreach (['a.example', 'b.example', 'c.example', 'd.example', 'e.example'] as $i => $domain) {
            CourtSource::create([
                'court_name' => 'Court '.$i,
                'jurisdiction' => 'EC261',
                'domain' => $domain,
                'is_active' => true,
            ]);
        }

        config([
            'services.google_search.key' => '',
            'services.google_search.cx' => '',
            'services.brave_search.key' => '',
        ]);

        $emptyRss = '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>';
        Http::fake([
            'news.google.com/*' => Http::response($emptyRss, 200),
        ]);

        $this->actingAs($user)
            ->get('/search/cases?q=aviation&jurisdiction=EC261&live_search=1')
            ->assertOk();

        $newsCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'news.google.com'))
            ->count();

        // 3 capped sources + 1 general fallback = 4 external calls, not 5+
        $this->assertSame(4, $newsCalls);
    }

    public function test_ai_search_stops_classifying_after_decider_error(): void
    {
        // A failing decider must be called once, not once per candidate:
        // each call is a remote HTTP request with its own timeout.
        $user = $this->makeUser('decider-error@example.com');

        $item = fn (int $n) => '<item>'
            .'<title>EC261 court judgment number '.$n.'</title>'
            .'<link>https://www.example.gov/judgment-'.$n.'</link>'
            .'<source url="https://www.example.gov">Example Court</source>'
            .'<description>Court judgment on EC261 compensation.</description>'
            .'</item>';
        $googleRss = '<?xml version="1.0"?><rss version="2.0"><channel>'
            .$item(1).$item(2).$item(3)
            .'</channel></rss>';

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->actingAs($user)
            ->get('/search/cases?q=compensation&live_search=1')
            ->assertOk()
            ->assertSee('Live Search Results')
            // Candidates are still shown as unverified leads, not hidden.
            ->assertSee('EC261 court judgment number 1');

        $deciderCalls = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'decisions'))
            ->count();

        $this->assertSame(1, $deciderCalls);
    }

    public function test_quick_add_redirects_with_source_domain_for_spanish_court(): void
    {
        $user = $this->makeUser('quick-add-es@example.com');

        $response = $this->actingAs($user)
            ->post('/search/cases/quick-add', [
                'url' => 'https://www.poderjudicial.es/juzgados',
            ]);

        $response->assertRedirect();
        $this->assertStringContainsString(
            'source_domain=poderjudicial.es',
            (string) $response->headers->get('Location')
        );
        $this->assertDatabaseHas('court_sources', [
            'domain' => 'poderjudicial.es',
            'jurisdiction' => 'EC261',
            'is_active' => true,
        ]);
    }

    public function test_search_page_shows_manage_database_button(): void
    {
        $user = $this->makeUser('db-button@example.com');

        $this->actingAs($user)
            ->get('/search/cases')
            ->assertOk()
            ->assertSee('Manage Court Database');
    }

    public function test_court_database_page_lists_decisions_and_sources(): void
    {
        $user = $this->makeUser('db-list@example.com');

        CourtDecision::create([
            'case_name' => 'Database Listed Judgment',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Listed principle.',
            'is_verified' => true,
        ]);
        CourtSource::create([
            'court_name' => 'Listed Court Source',
            'jurisdiction' => 'EC261',
            'domain' => 'listed.example',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('court_decisions.database'))
            ->assertOk()
            ->assertSee('Court Decisions Database')
            ->assertSee('Database Listed Judgment')
            ->assertSee('Listed Court Source')
            ->assertSee('listed.example');
    }

    public function test_court_database_requires_authentication(): void
    {
        $this->get(route('court_decisions.database'))
            ->assertRedirect(route('login'));
    }

    public function test_court_decision_can_be_edited(): void
    {
        $user = $this->makeUser('db-edit@example.com');
        $decision = CourtDecision::create([
            'case_name' => 'Old Case Name',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Old principle.',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->get(route('court_decisions.edit', $decision))
            ->assertOk()
            ->assertSee('Old Case Name');

        // is_verified intentionally omitted: an unticked checkbox must unset it.
        $this->actingAs($user)
            ->put(route('court_decisions.update', $decision), [
                'case_name' => 'New Case Name',
                'court' => 'Edited Court',
                'jurisdiction' => 'UK261',
                'decision_date' => '2026-02-02',
                'principle' => 'New principle.',
            ])
            ->assertRedirect(route('court_decisions.database'));

        $this->assertDatabaseHas('court_decisions', [
            'id' => $decision->id,
            'case_name' => 'New Case Name',
            'court' => 'Edited Court',
            'jurisdiction' => 'UK261',
            'is_verified' => false,
        ]);
    }

    public function test_court_decision_update_rejects_invalid_jurisdiction(): void
    {
        $user = $this->makeUser('db-edit-invalid@example.com');
        $decision = CourtDecision::create([
            'case_name' => 'Case To Keep',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Principle.',
        ]);

        $this->actingAs($user)
            ->put(route('court_decisions.update', $decision), [
                'case_name' => 'Case To Keep',
                'court' => 'Test Court',
                'jurisdiction' => 'INVALID',
                'decision_date' => '2026-01-01',
                'principle' => 'Principle.',
            ])
            ->assertSessionHasErrors(['jurisdiction']);
    }

    public function test_court_decision_can_be_deleted(): void
    {
        $user = $this->makeUser('db-delete@example.com');
        $decision = CourtDecision::create([
            'case_name' => 'Case To Delete',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Principle.',
        ]);

        $this->actingAs($user)
            ->delete(route('court_decisions.destroy', $decision))
            ->assertRedirect(route('court_decisions.database'));

        $this->assertDatabaseMissing('court_decisions', ['id' => $decision->id]);
    }

    public function test_court_source_can_be_updated_and_deleted(): void
    {
        $user = $this->makeUser('db-source-edit@example.com');
        $source = CourtSource::create([
            'court_name' => 'Old Source Name',
            'jurisdiction' => 'EC261',
            'domain' => 'old.example',
            'is_active' => true,
        ]);

        // Full URL input must be normalized to the bare domain; omitting the
        // is_active checkbox must deactivate the source.
        $this->actingAs($user)
            ->put(route('court_sources.update', $source), [
                'court_name' => 'New Source Name',
                'jurisdiction' => 'UK261',
                'domain' => 'https://www.new.example.gov.uk/path',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('court_sources', [
            'id' => $source->id,
            'court_name' => 'New Source Name',
            'domain' => 'new.example.gov.uk',
            'is_active' => false,
        ]);

        $this->actingAs($user)
            ->delete(route('court_sources.destroy', $source))
            ->assertRedirect();

        $this->assertDatabaseMissing('court_sources', ['id' => $source->id]);
    }

    public function test_live_result_save_form_uses_candidate_date_and_valid_jurisdiction(): void
    {
        $user = $this->makeUser('live-form@example.com');

        $googleRss = '<?xml version="1.0"?><rss version="2.0"><channel><item>'
            .'<title>EC261 Judgment: Ryanair delayed flight compensation</title>'
            .'<link>https://www.courts.gov.uk/ec261-judgment</link>'
            .'<source url="https://www.courts.gov.uk">UK Courts</source>'
            .'<description>Humanitarian judgment regarding EC261 compensation for delayed flights.</description>'
            .'<pubDate>Thu, 15 Jan 2026 10:00:00 GMT</pubDate>'
            .'</item></channel></rss>';

        Http::fake([
            'news.google.com/*' => Http::response($googleRss, 200),
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'is_court_decision' => ['type' => 'noul', 'noul' => 0.9],
                    'jurisdiction' => ['type' => 'choice', 'choice' => 'EC261'],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->get('/search/cases?q=compensation&live_search=1')
            ->assertOk()
            // decision_date comes from the article's publication date...
            ->assertSee('name="decision_date" value="2026-01-15"', false)
            // ...and jurisdiction is normalized to a value store() accepts.
            ->assertSee('name="jurisdiction" value="EC261"', false);
    }

    public function test_court_database_links_case_name_to_source_url(): void
    {
        $user = $this->makeUser('db-link@example.com');

        CourtDecision::create([
            'case_name' => 'Linked Judgment Case',
            'court' => 'Test Court',
            'jurisdiction' => 'EC261',
            'decision_date' => '2026-01-01',
            'principle' => 'Linked principle.',
            'source_url' => 'https://example.gov/my-case',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->get(route('court_decisions.database'))
            ->assertOk()
            ->assertSee('href="https://example.gov/my-case"', false);
    }

    public function test_quick_add_detects_dutch_court_as_ec261(): void
    {
        $user = $this->makeUser('quick-add-nl@example.com');

        $this->actingAs($user)
            ->post('/search/cases/quick-add', [
                'url' => 'https://www.rechtspraak.nl/uitspraken',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('court_sources', [
            'domain' => 'rechtspraak.nl',
            'jurisdiction' => 'EC261',
            'court_name' => 'Rechtspraak (Netherlands)',
        ]);
    }
}