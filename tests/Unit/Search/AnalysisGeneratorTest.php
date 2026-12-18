<?php

namespace Tests\Unit\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Services\Research\PerplexityDecider;
use App\Services\Search\AnalysisGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

class AnalysisGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private PerplexityDecider&MockObject $decider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.live_search.ai_analysis' => true,
            'services.nvidia_ai_enabled' => true,
        ]);

        $this->decider = $this->createMock(PerplexityDecider::class);
    }

    private function generator(): AnalysisGenerator
    {
        return new AnalysisGenerator($this->decider);
    }

    public function test_generates_scope_airports_court_matches_and_ai_analysis(): void
    {
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $de = Country::create(['name' => 'Germany', 'code' => 'DE']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Airport', 'country_id' => $de->id]);
        CourtDecision::create([
            'case_name' => 'Test Strike Judgment',
            'citation' => '[2026] TEST 1',
            'court' => 'Test Court',
            'jurisdiction' => 'UK261',
            'decision_date' => '2026-01-01',
            'principle' => 'Strikes by carrier staff are not extraordinary circumstances.',
            'is_verified' => true,
        ]);

        $this->decider->method('decide')->willReturn([
            'model' => 'pplx-decider-v1.3',
            'error' => null,
            'answers' => [
                'disruption_cause' => ['type' => 'choice', 'choice' => 'strike', 'confidence' => 0.9],
                'affected_airlines' => ['type' => 'choice', 'choice' => 'single', 'confidence' => 0.9],
                'affected_airports' => ['type' => 'noul', 'noul' => 0.5],
            ],
        ]);

        $analysis = $this->generator()->generate(
            [[
                'title' => 'Heathrow Airport strike disruption hits travel',
                'snippet' => 'Flights at LHR disrupted amid strike action nationwide across UK airports, also FRA Frankfurt Airport disrupted in the United Kingdom',
                'date' => '2026-05-14',
            ]],
            [],
            'LHR',
            '2026-05-14',
            3,
            'United Kingdom',
            false,
        );

        $this->assertSame(3, $analysis['filteredOut']);
        $this->assertSame('2026-05-14', $analysis['earliestDate']);
        $this->assertArrayHasKey('FRA', $analysis['otherAirports']);
        $this->assertContains('nationwide', $analysis['scopeSignals']);
        $this->assertSame('Test Strike Judgment', $analysis['courtMatches'][0]['case_name']);
        $this->assertStringContainsString('no matching local EoC record', $analysis['recommendation']);
        $this->assertSame('ok', $analysis['aiAnalysis']['status']);
        $this->assertSame('strike', $analysis['aiAnalysis']['cause']);
    }

    public function test_empty_results_recommend_coverage_gap_and_skip_ai(): void
    {
        $analysis = $this->generator()->generate([], [], 'LHR', null, 0, 'United Kingdom', false);

        $this->assertStringContainsString('coverage gap', $analysis['recommendation']);
        $this->assertSame('skipped', $analysis['aiAnalysis']['status']);
    }

    public function test_existing_local_event_changes_recommendation(): void
    {
        $this->decider->method('decide')->willReturn([
            'model' => 'pplx-decider-v1.3',
            'error' => null,
            'answers' => [],
        ]);

        $analysis = $this->generator()->generate(
            [['title' => 'Heathrow Airport strike disruption', 'snippet' => 'LHR strike', 'date' => '2026-05-14']],
            [['event_type' => 'airline_strike']],
            'LHR',
            '2026-05-14',
            0,
            'United Kingdom',
            false,
        );

        $this->assertStringContainsString('already recorded', $analysis['recommendation']);
    }

    public function test_unverified_lead_only_local_event_changes_recommendation(): void
    {
        $this->decider->method('decide')->willReturn([
            'model' => 'pplx-decider-v1.3',
            'error' => null,
            'answers' => [],
        ]);

        $analysis = $this->generator()->generate(
            [['title' => 'Heathrow Airport strike disruption', 'snippet' => 'LHR strike', 'date' => '2026-05-14']],
            [['event_type' => 'airline_strike', 'grade' => 'unverified_lead', 'is_verified' => false]],
            'LHR',
            '2026-05-14',
            0,
            'United Kingdom',
            false,
        );

        $this->assertStringContainsString('Only an unverified lead is recorded', $analysis['recommendation']);
        $this->assertStringContainsString('a lead alone does not confirm', $analysis['recommendation']);
    }

    public function test_ai_analysis_skipped_when_disabled_by_default(): void
    {
        config(['services.live_search.ai_analysis' => false]);

        $this->decider->expects($this->never())->method('decide');

        $analysis = $this->generator()->generate(
            [['title' => 'Heathrow Airport strike disruption', 'snippet' => 'LHR strike', 'date' => '2026-05-14']],
            [],
            'LHR',
            '2026-05-14',
            0,
            'United Kingdom',
            false,
        );

        $this->assertSame('skipped', $analysis['aiAnalysis']['status']);
        $this->assertSame('AI analysis disabled.', $analysis['aiAnalysis']['error']);
    }

    public function test_ai_analysis_skipped_when_hosted_ai_disabled(): void
    {
        config([
            'services.live_search.ai_analysis' => true,
            'services.nvidia_ai_enabled' => false,
        ]);

        $this->decider->expects($this->never())->method('decide');

        $analysis = $this->generator()->generate(
            [['title' => 'Heathrow Airport strike disruption', 'snippet' => 'LHR strike', 'date' => '2026-05-14']],
            [],
            'LHR',
            '2026-05-14',
            0,
            'United Kingdom',
            false,
        );

        $this->assertSame('skipped', $analysis['aiAnalysis']['status']);
        $this->assertSame('Hosted AI is disabled.', $analysis['aiAnalysis']['error']);
    }
}
