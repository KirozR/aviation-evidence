<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\User;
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
}
