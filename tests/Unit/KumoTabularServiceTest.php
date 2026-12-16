<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\KumoTabularService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KumoTabularServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeClaim(string $internalId, ?string $recommendation): Claim
    {
        return Claim::create([
            'internal_id' => $internalId,
            'status' => 'open',
            'jurisdiction' => 'EC261',
            'claim_type' => 'cancellation',
            'compensation_amount' => 250,
            'eoc_recommendation' => $recommendation,
        ]);
    }

    public function test_predicts_outcome_from_labeled_context(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.kumo_tabular.enabled' => true,
            'services.kumo_tabular.key' => 'test-kumo-key',
            'services.kumo_tabular.endpoint' => 'https://ai.api.nvidia.com/v1/structured-data/nvidia/kumo-tabular/predictions',
            'services.kumo_tabular.model' => 'kumo-tabular',
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $this->makeClaim('LAB-P'.$i, 'Pursue');
            $this->makeClaim('LAB-C'.$i, 'Recommend Closure');
        }

        $query = $this->makeClaim('QUERY-1', null);

        Http::fake([
            'ai.api.nvidia.com/v1/structured-data/nvidia/kumo-tabular/predictions*' => Http::response([
                'predictions' => [[
                    'prediction' => 'pursue',
                    'probabilities' => ['pursue' => 0.72, 'close_or_hold' => 0.28],
                ]],
            ], 200),
        ]);

        $result = app(KumoTabularService::class)->predictClaimOutcome($query);

        $this->assertNull($result['error']);
        $this->assertSame('pursue', $result['prediction']);
        $this->assertSame(12, $result['context_size']);
        $this->assertEqualsWithDelta(0.72, $result['probabilities']['pursue'] ?? null, 0.0001);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-kumo-key')
            && count($request['context']['instance_table']['rows']) === 12
            && count($request['predict']['instance_table']['rows']) === 1);
    }

    public function test_insufficient_labeled_claims_returns_clear_error(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.kumo_tabular.enabled' => true,
            'services.kumo_tabular.key' => 'test-kumo-key',
        ]);

        $query = $this->makeClaim('QUERY-ONLY', null);

        $result = app(KumoTabularService::class)->predictClaimOutcome($query);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Insufficient labeled claims', $result['error']);
    }

    public function test_kumo_is_disabled_by_default(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.kumo_tabular.enabled' => false,
            'services.kumo_tabular.key' => 'test-kumo-key',
        ]);

        Http::fake();

        $query = $this->makeClaim('QUERY-DISABLED', null);

        $result = app(KumoTabularService::class)->predictClaimOutcome($query);

        $this->assertSame('disabled', $result['status']);
        $this->assertNull($result['prediction']);
        $this->assertStringContainsString('disabled', $result['error']);

        Http::assertNothingSent();
    }
}
