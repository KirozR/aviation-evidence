<?php

namespace App\Services\Research;

use Illuminate\Http\Client\Response;

class NemotronRerankService
{
    private NvidiaApiClient $client;
    private string $model;
    private const TIMEOUT_SECONDS = 120;

    public function __construct(?NvidiaApiClient $client = null)
    {
        $this->client = $client ?? new NvidiaApiClient(configKey: 'nemotron_rerank');
        $this->model = (string) config('services.nemotron_rerank.model', 'nvidia/nemotron-3.5-rerank-1b');
    }

    /**
     * @param array<array{title?: string, text?: string, source?: string, url?: string, index?: int}> $passages
     * @return array{rankings: array<array<string, mixed>>, error: string|null, model: string|null}
     */
    public function rerank(string $query, array $passages): array
    {
        $model = $this->model;

        if (! $this->client->hasApiKey()) {
            return ['rankings' => [], 'error' => 'Nemotron reranker key not configured.', 'model' => $model];
        }
        if (trim($query) === '' || $passages === []) {
            return ['rankings' => [], 'error' => null, 'model' => $model];
        }

        $apiPassages = [];
        foreach (array_slice($passages, 0, 512) as $index => $passage) {
            $text = trim((string) ($passage['text'] ?? implode(' — ', array_filter([
                $passage['title'] ?? '',
                $passage['source'] ?? '',
                $passage['url'] ?? '',
            ]))));
            if ($text !== '') {
                $apiPassages[] = ['text' => $text];
            }
        }

        if ($apiPassages === []) {
            return ['rankings' => [], 'error' => null, 'model' => $model];
        }

        try {
            $response = $this->client->post('', [
                'model' => $model,
                'truncate' => 'END',
                'query' => ['text' => trim($query)],
                'passages' => $apiPassages,
            ]);

            if ($response->failed()) {
                return [
                    'rankings' => [],
                    'error' => 'Nemotron rerank error (HTTP '.$response->status().'): '.$this->client->errorDetail($response),
                    'model' => $model,
                ];
            }

            $data = $response->json();
            $rawRankings = is_array($data['rankings'] ?? null) ? $data['rankings'] : [];
            $rankings = [];

            foreach ($rawRankings as $ranking) {
                $apiIndex = (int) ($ranking['index'] ?? -1);
                if ($apiIndex < 0 || ! isset($apiPassages[$apiIndex])) {
                    continue;
                }

                $original = array_slice($passages, 0, 512)[$apiIndex] ?? null;
                if (! is_array($original)) {
                    continue;
                }

                $rankings[] = array_merge($original, [
                    'rerankIndex' => $apiIndex,
                    'rerankLogit' => (float) ($ranking['logit'] ?? 0),
                ]);
            }

            return ['rankings' => $rankings, 'error' => null, 'model' => $model];
        } catch (\Throwable $e) {
            return ['rankings' => [], 'error' => 'Nemotron rerank error: '.$e->getMessage(), 'model' => $model];
        }
    }
}
