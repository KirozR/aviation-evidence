<?php

namespace Tests\Unit;

use App\Models\NemotronEmbedding;
use App\Services\Research\NemotronEmbedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NemotronEmbedServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_nemotron_embedding_endpoint_returns_vector(): void
    {
        config([
            'services.nemotron_embed.key' => 'test-nemotron-key',
            'services.nemotron_embed.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nemotron_embed.model' => 'nvidia/nemotron-3.5-embed-8b',
        ]);

        Http::fake([
            'integrate.api.nvidia.com/v1/embeddings' => Http::response([
                'data' => [['embedding' => [0.1, 0.2, 0.3]]],
            ], 200),
        ]);

        $result = app(NemotronEmbedService::class)->embed('London Heathrow strike', 'query', 'text');

        $this->assertNull($result['error']);
        $this->assertSame([0.1, 0.2, 0.3], $result['embedding']);
        $this->assertSame(3, $result['dimensions']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-nemotron-key')
            && $request->url() === 'https://integrate.api.nvidia.com/v1/embeddings');
    }

    public function test_semantic_search_ranks_stored_vectors(): void
    {
        config([
            'services.nemotron_embed.key' => 'test-nemotron-key',
            'services.nemotron_embed.model' => 'nvidia/nemotron-3.5-embed-8b',
        ]);

        NemotronEmbedding::create([
            'entity_type' => 'eoc_event',
            'entity_id' => 1,
            'content_hash' => hash('sha256', 'test'),
            'model' => 'nvidia/nemotron-3.5-embed-8b',
            'dimensions' => 3,
            'vector' => json_encode([1.0, 0.0, 0.0]),
        ]);

        Http::fake([
            'integrate.api.nvidia.com/v1/embeddings' => Http::response([
                'data' => [['embedding' => [1.0, 0.0, 0.0]]],
            ], 200),
        ]);

        $result = app(NemotronEmbedService::class)->search('airport strike', 5);

        $this->assertNull($result['error']);
        $this->assertNotEmpty($result['matches']);
        $this->assertGreaterThanOrEqual(0.99, $result['matches'][0]['score']);
    }
}
