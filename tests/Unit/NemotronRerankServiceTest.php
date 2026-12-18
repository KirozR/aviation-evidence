<?php

namespace Tests\Unit;

use App\Services\Research\NemotronRerankService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NemotronRerankServiceTest extends TestCase
{
    public function test_reranker_rankings_are_attached_to_original_passages(): void
    {
        config([
            'services.nemotron_rerank.key' => 'test-rerank-key',
            'services.nemotron_rerank.endpoint' => 'https://ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking',
            'services.nemotron_rerank.model' => 'nvidia/nemotron-3.5-rerank-1b',
        ]);

        Http::fake([
            'ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking' => Http::response([
                'rankings' => [
                    ['index' => 0, 'logit' => -3.4115803],
                    ['index' => 1, 'logit' => -3.7264743],
                ],
            ], 200),
        ]);

        $result = app(NemotronRerankService::class)->rerank(
            'London Heathrow Airport strike disruption',
            [
                ['title' => 'Heathrow strike', 'text' => 'London Heathrow staff strike cancellations', 'url' => 'https://example.com/heathrow'],
                ['title' => 'Madrid weather', 'text' => 'Madrid airport weather disruption', 'url' => 'https://example.com/madrid'],
            ]
        );

        $this->assertNull($result['error']);
        $this->assertCount(2, $result['rankings']);
        $this->assertSame('Heathrow strike', $result['rankings'][0]['title']);
        $this->assertEquals(-3.4115803, $result['rankings'][0]['rerankLogit']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-rerank-key')
            && $request->url() === 'https://ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking');
    }

    public function test_reranker_returns_clear_missing_key_error(): void
    {
        config(['services.nemotron_rerank.key' => '']);

        $result = app(NemotronRerankService::class)->rerank('Heathrow strike', [
            ['text' => 'London Heathrow staff strike'],
        ]);

        $this->assertSame('Nemotron reranker key not configured.', $result['error']);
        $this->assertSame([], $result['rankings']);
    }
}
