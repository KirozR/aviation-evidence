<?php

namespace App\Services\Research;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * NVIDIA NIM researcher (Perplexity Decider / hosted model).
 *
 * Retrieves live, cited research answers for open-source disruption evidence
 * queries. Requires NVIDIA_API_KEY in .env (read from config('services.nvidia.key')).
 *
 * Engine failures are reported, not hidden — callers get a plain array with
 * an 'error' key when the API is unreachable or misconfigured.
 */
class NvidiaResearcher
{
    private const TIMEOUT_SECONDS = 30;

    /**
     * Research a query and return cited results as plain arrays.
     *
     * @return array{results: array<array<string, mixed>>, error: string|null, model: string|null}
     */
    public function research(string $query): array
    {
        $key = trim((string) config('services.nvidia.key', ''));
        $baseUrl = rtrim((string) config('services.nvidia.base_url', 'https://integrate.api.nvidia.com/v1'), '/');
        $model = config('services.nvidia.model', 'perplexity-ai/pplx-decider-v1-3');

        if ($key === '') {
            return [
                'results' => [],
                'error' => 'NVIDIA_API_KEY not configured — set it in .env',
                'model' => $model,
            ];
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'Authorization' => 'Bearer '.$key,
                    'Accept' => 'application/json',
                ])
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are a research assistant. Answer with concise, cited facts. Include source URLs where available.'],
                        ['role' => 'user', 'content' => $query],
                    ],
                    'temperature' => 0.2,
                    'max_tokens' => 1024,
                ]);

            $response->throw();

            $data = $response->json();
            $choices = $data['choices'] ?? [];

            $results = [];
            foreach ($choices as $choice) {
                $message = $choice['message'] ?? [];
                $content = trim((string) ($message['content'] ?? ''));

                // NVIDIA NIM may include citations/sources in the response.
                $citations = $this->extractCitations($content);

                $results[] = [
                    'title' => 'NVIDIA Research — '.$query,
                    'content' => $content,
                    'snippet' => substr($content, 0, 300),
                    'citations' => $citations,
                    'source' => 'NVIDIA NIM ('.$model.')',
                    'engine' => 'nvidia',
                    'date' => Carbon::now()->toDateString(),
                ];
            }

            return [
                'results' => $results,
                'error' => null,
                'model' => $model,
            ];

        } catch (\Throwable $e) {
            return [
                'results' => [],
                'error' => 'NVIDIA researcher error: '.$e->getMessage(),
                'model' => $model,
            ];
        }
    }

    /**
     * Pull candidate URLs out of the response text so callers can verify sources.
     *
     * @return array<string>
     */
    private function extractCitations(string $content): array
    {
        preg_match_all('/https?:\/\/[^\s\)]+/', $content, $matches);

        return array_unique(array_map(fn ($url) => rtrim(trim($url), '.,);]'), $matches[0]));
    }
}
