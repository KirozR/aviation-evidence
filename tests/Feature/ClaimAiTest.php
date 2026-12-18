<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use App\Services\Claims\ClaimAiAssistant;
use App\Services\Claims\ClaimAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClaimAiTest extends TestCase
{
    use RefreshDatabase;

    private function makeClaim(): Claim
    {
        $claim = Claim::create([
            'internal_id' => 'CLM-AI-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'cancellation',
            'status' => 'open',
            'refusal_reason' => 'Technical fault with the aircraft.',
        ]);

        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'BA2490',
            'airline_name' => 'British Airways',
            'dep_airport' => 'LHR',
            'arr_airport' => 'FCO',
            'dep_date' => '2026-12-10',
        ]);

        return $claim;
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'AI Tester',
            'email' => 'ai-tester@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    private function fakeNvidia(): void
    {
        config([
            'services.nvidia.key' => 'test-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'nvidia/nemotron-3-ultra-550b-a55b',
            'services.nvidia.decision_model' => 'perplexity-ai/pplx-decider-v1.3',
            'services.nvidia.decisions_url' => 'https://integrate.api.nvidia.com/v1/decisions',
        ]);

        Http::fake([
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response([
                'model' => 'pplx-decider-v1.3',
                'answers' => [
                    'event_category' => [
                        'type' => 'choice',
                        'choice' => 'technical',
                        'confidence' => 0.99,
                        'probabilities' => ['technical' => 0.99],
                    ],
                    'airline_attributable' => ['type' => 'noul', 'noul' => 0.95],
                    'evidence_strength' => [
                        'type' => 'score',
                        'score' => 2.5,
                        'confidence' => 0.8,
                        'legend' => [],
                        'probabilities' => [],
                    ],
                ],
                'usage' => ['input_tokens' => 120, 'output_tokens' => 3],
            ], 200),
            '*integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => 'A technical fault was reported. Source: https://example.com/ba2490',
                    ],
                ]],
            ], 200),
        ]);
    }

    private function fakeDecider(float $noul, float $score, string $choice = 'technical', int $decisionsStatus = 200, ?string $chatContent = null): void
    {
        config([
            'services.nvidia.key' => 'test-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'nvidia/nemotron-3-ultra-550b-a55b',
            'services.nemotron_decision.key' => 'test-key',
            'services.nemotron_decision.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nemotron_decision.model' => 'perplexity-ai/pplx-decider-v1.3',
        ]);

        $decisionsBody = $decisionsStatus === 200 ? [
            'model' => 'pplx-decider-v1.3',
            'answers' => [
                'event_category' => [
                    'type' => 'choice',
                    'choice' => $choice,
                    'confidence' => 0.99,
                    'probabilities' => [$choice => 0.99],
                ],
                'airline_attributable' => ['type' => 'noul', 'noul' => $noul],
                'evidence_strength' => [
                    'type' => 'score',
                    'score' => $score,
                    'confidence' => 0.8,
                    'legend' => [],
                    'probabilities' => [],
                ],
            ],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 3],
        ] : ['error' => 'decider unavailable'];

        Http::fake([
            '*integrate.api.nvidia.com/v1/decisions*' => Http::response($decisionsBody, $decisionsStatus),
            '*integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => $chatContent ?? 'A technical fault was reported. Source: https://example.com/ba2490',
                    ],
                ]],
            ], 200),
        ]);
    }

    public function test_ai_triage_persists_advisory_result_and_audit_log(): void
    {
        $this->fakeNvidia();
        $claim = $this->makeClaim();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        $this->assertSame('technical', $claim->ai_triage['category']);
        $this->assertSame('Pursue — cause appears airline-attributable and evidence is reasonably strong.', $claim->ai_triage['suggestion']);
        $this->assertNotNull($claim->ai_triaged_at);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'ai_triage_claim',
            'resource_type' => 'Claim',
            'resource_id' => $claim->id,
        ]);

        $this->actingAs($user)
            ->get(route('claims.show', $claim))
            ->assertOk()
            ->assertSee('AI Assistants')
            ->assertSee('Technical')
            ->assertSee('95.0%');
    }

    public function test_ai_research_persists_cited_results_and_audit_log(): void
    {
        $this->fakeNvidia();
        $claim = $this->makeClaim();

        $this->actingAs($this->makeUser())
            ->post(route('claims.ai-research', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        $this->assertCount(1, $claim->ai_research['results']);
        $this->assertContains('https://example.com/ba2490', $claim->ai_research['results'][0]['citations']);
        $this->assertNotNull($claim->ai_researched_at);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'ai_research_claim',
            'resource_type' => 'Claim',
            'resource_id' => $claim->id,
        ]);
    }

    public function test_ai_triage_suggests_gathering_more_evidence_when_attributable_but_evidence_is_weak(): void
    {
        $this->fakeDecider(noul: 0.85, score: 1.0, choice: 'technical');
        $claim = $this->makeClaim();

        $this->actingAs($this->makeUser())
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        $this->assertSame('technical', $claim->ai_triage['category']);
        $this->assertSame('Pursue — cause appears airline-attributable, but gather more evidence first.', $claim->ai_triage['suggestion']);
        $this->assertNull($claim->ai_triage['error']);
        $this->assertNotNull($claim->ai_triaged_at);
    }

    public function test_ai_triage_suggests_likely_extraordinary_when_not_airline_attributable(): void
    {
        $this->fakeDecider(noul: 0.15, score: 3.0, choice: 'weather');
        $claim = $this->makeClaim();

        $this->actingAs($this->makeUser())
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        $this->assertSame('weather', $claim->ai_triage['category']);
        $this->assertSame('Likely extraordinary circumstances — consider closure, subject to human review.', $claim->ai_triage['suggestion']);
        $this->assertNull($claim->ai_triage['error']);
        $this->assertNotNull($claim->ai_triaged_at);
    }

    public function test_ai_triage_persists_decider_error_without_category_or_suggestion(): void
    {
        $this->fakeDecider(noul: 0.95, score: 2.5, decisionsStatus: 500);
        $claim = $this->makeClaim();

        $this->actingAs($this->makeUser())
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        $this->assertSame([], $claim->ai_triage['answers']);
        $this->assertNull($claim->ai_triage['category']);
        $this->assertNull($claim->ai_triage['suggestion']);
        $this->assertStringContainsString('Perplexity Decider error (HTTP 500)', $claim->ai_triage['error']);
        $this->assertNotNull($claim->ai_triaged_at);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'ai_triage_claim',
            'resource_type' => 'Claim',
            'resource_id' => $claim->id,
        ]);
    }

    public function test_safety_guard_flags_ai_triage_but_decider_still_runs_with_warning(): void
    {
        $guardVerdict = json_encode([
            'User Safety' => 'unsafe',
            'Response Safety' => 'safe',
            'Safety Categories' => 'Violence',
        ]);

        $this->fakeDecider(noul: 0.95, score: 2.5, chatContent: $guardVerdict);
        config([
            'services.safety_guard.key' => 'test-guard-key',
            'services.safety_guard.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.safety_guard.model' => 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3',
        ]);

        $claim = $this->makeClaim();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        // Flagged, but NOT blocked: the triage result is kept for review/learning.
        $this->assertSame('unsafe', $claim->ai_triage['safety']['user_safety']);
        $this->assertSame('technical', $claim->ai_triage['category']);
        $this->assertNotNull($claim->ai_triage['suggestion']);
        $this->assertNull($claim->ai_triage['error']);
        $this->assertStringContainsString('Safety Guard flagged this claim summary (Violence)', $claim->ai_triage['safety_warning']);
        $this->assertStringContainsString('please verify before relying on or sharing them', $claim->ai_triage['safety_warning']);
        $this->assertNotNull($claim->ai_triaged_at);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/decisions'));
        $this->assertDatabaseHas('audit_log', [
            'action' => 'ai_triage_claim',
            'resource_type' => 'Claim',
            'resource_id' => $claim->id,
        ]);

        $this->actingAs($user)
            ->get(route('claims.show', $claim))
            ->assertOk()
            ->assertSee('Safety Guard flagged this claim summary (Violence)');
    }

    public function test_safety_guard_flags_research_output_but_results_are_kept_with_warning(): void
    {
        config([
            'services.nvidia.key' => 'test-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'nvidia/nemotron-3-ultra-550b-a55b',
            'services.safety_guard.key' => 'test-guard-key',
            'services.safety_guard.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.safety_guard.model' => 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3',
        ]);

        $safeVerdict = json_encode(['User Safety' => 'safe', 'Response Safety' => 'safe', 'Safety Categories' => '']);
        $unsafeVerdict = json_encode(['User Safety' => 'safe', 'Response Safety' => 'unsafe', 'Safety Categories' => 'Violence']);

        // Call order: guard(query) -> researcher -> guard(output).
        Http::fake([
            '*integrate.api.nvidia.com/v1/chat/completions*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => $safeVerdict]]]], 200)
                ->push(['choices' => [['message' => ['content' => 'A technical fault was reported. Source: https://example.com/ba2490']]]], 200)
                ->push(['choices' => [['message' => ['content' => $unsafeVerdict]]]], 200),
        ]);

        $claim = $this->makeClaim();

        $this->actingAs($this->makeUser())
            ->post(route('claims.ai-research', $claim))
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();

        // Flagged output is kept (with its citation), not discarded.
        $this->assertCount(1, $claim->ai_research['results']);
        $this->assertContains('https://example.com/ba2490', $claim->ai_research['results'][0]['citations']);
        $this->assertNull($claim->ai_research['error']);
        $this->assertSame('unsafe', $claim->ai_research['safety']['response_safety']);
        $this->assertStringContainsString('Safety Guard flagged the generated research output (Violence)', $claim->ai_research['safety_warning']);
        $this->assertNotNull($claim->ai_researched_at);
    }

    public function test_findings_report_summarises_both_airports_and_triage(): void
    {
        $this->fakeNvidia();
        $claim = $this->makeClaim();
        $user = $this->makeUser();

        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $it = Country::create(['name' => 'Italy', 'code' => 'IT']);
        $lhr = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);
        $fco = Airport::create(['iata_code' => 'FCO', 'name' => 'Rome Fiumicino Airport', 'country_id' => $it->id]);
        EocEvent::create([
            'event_type' => 'weather',
            'description' => 'Test storm closure at LHR airport',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'airport_id' => $lhr->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'source_name' => 'Reuters',
            'source_url' => 'https://example.com/lhr-storm',
            'is_verified' => true,
        ]);
        EocEvent::create([
            'event_type' => 'airline_strike',
            'description' => 'Test strike closure at FCO airport',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'airport_id' => $fco->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'source_name' => 'Reuters',
            'source_url' => 'https://example.com/fco-strike',
            'is_verified' => true,
        ]);

        $this->actingAs($user)
            ->post(route('claims.ai-triage', $claim))
            ->assertRedirect(route('claims.show', $claim));

        app(ClaimAssessmentService::class)->assess($claim);

        $report = app(ClaimAiAssistant::class)->findingsReport($claim->fresh());

        $this->assertSame('LHR', $report['airports'][0]['dep_code']);
        $this->assertSame('Test storm closure at LHR airport', $report['airports'][0]['dep_event']['description']);
        $this->assertSame('FCO', $report['airports'][0]['arr_code']);
        $this->assertSame('Test strike closure at FCO airport', $report['airports'][0]['arr_event']['description']);
        $this->assertSame('technical', $report['triage']['category']);
        $this->assertSame(0.95, $report['triage']['attribution']);
        $this->assertSame(2.5, $report['triage']['evidence']);
        $this->assertSame('eoc_confirmed', $report['checker']['status']);
        $this->assertSame('Recommend Closure', $report['checker']['recommendation']);

        $this->actingAs($user)
            ->get(route('claims.show', $claim))
            ->assertOk()
            ->assertSee('Findings Report')
            ->assertSee('Test storm closure at LHR airport')
            ->assertSee('Test strike closure at FCO airport');
    }
}
