<?php

namespace App\Services\Research;

use App\Models\NemotronEmbedding;
use Illuminate\Http\Client\Response;

class NemotronEmbedService
{
    private NvidiaApiClient $client;
    private string $model;

    public function __construct(?NvidiaApiClient $client = null)
    {
        $this->client = $client ?? new NvidiaApiClient(configKey: 'nemotron_embed');
        $this->model = (string) config('services.nemotron_embed.model', 'nvidia/nemotron-3.5-embed-8b');
    }

    /**
     * @return array{embedding: array<int, float>|null, dimensions: int, error: string|null, model: string|null}
     */
    public function embed(string $text, string $inputType = 'query', string $truncate = 'END'): array
    {
        $model = $this->model;

        if (! $this->client->hasApiKey()) {
            return ['embedding' => null, 'dimensions' => 0, 'error' => 'Nemotron embed key not configured.', 'model' => $model];
        }
        if (trim($text) === '') {
            return ['embedding' => null, 'dimensions' => 0, 'error' => null, 'model' => $model];
        }

        try {
            $response = $this->client->post('embeddings', [
                'model' => $model,
                'input' => [trim($text)],
                'input_type' => $inputType,
                'truncate' => $truncate,
            ]);

            if ($response->failed()) {
                return [
                    'embedding' => null,
                    'dimensions' => 0,
                    'error' => 'Nemotron embed error (HTTP '.$response->status().'): '.$this->client->errorDetail($response),
                    'model' => $model,
                ];
            }

            $data = $response->json();
            $embedding = is_array($data['data'][0]['embedding'] ?? null) ? $data['data'][0]['embedding'] : null;
            $dimensions = is_array($embedding) ? count($embedding) : 0;

            return ['embedding' => $embedding, 'dimensions' => $dimensions, 'error' => null, 'model' => $model];
        } catch (\Throwable $e) {
            return ['embedding' => null, 'dimensions' => 0, 'error' => 'Nemotron embed error: '.$e->getMessage(), 'model' => $model];
        }
    }

    /**
     * @return array{matches: array<int, array<string, mixed>>, error: string|null, model: string|null}
     */
    public function search(string $query, int $limit = 5): array
    {
        $model = $this->model;

        $embedResult = $this->embed($query, 'query', 'END');
        if ($embedResult['error'] !== null || ! is_array($embedResult['embedding'])) {
            return ['matches' => [], 'error' => $embedResult['error'], 'model' => $model];
        }

        $queryVector = $embedResult['embedding'];
        $stored = NemotronEmbedding::where('model', $model)->get();

        $matches = [];
        foreach ($stored as $row) {
            $vector = json_decode((string) $row->vector, true);
            if (! is_array($vector)) {
                continue;
            }
            $score = $this->cosineSimilarity($queryVector, $vector);
            $matches[] = [
                'entity_type' => $row->entity_type,
                'entity_id' => $row->entity_id,
                'score' => $score,
            ];
        }

        usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']);
        $matches = array_slice($matches, 0, $limit);

        return ['matches' => $matches, 'error' => null, 'model' => $model];
    }

    private function cosineSimilarity(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $dot += (float) $a[$i] * (float) $b[$i];
            $na += (float) $a[$i] * (float) $a[$i];
            $nb += (float) $b[$i] * (float) $b[$i];
        }
        $den = sqrt($na) * sqrt($nb);
        return $den > 0 ? $dot / $den : 0.0;
    }

    public function rebuildAll(): array
    {
        return ['eoc_event' => 0, 'court_decision' => 0, 'errors' => []];
    }
}