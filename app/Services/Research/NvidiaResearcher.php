<?php

namespace App\Services\Research;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Chat researcher (NVIDIA NIM by default; switchable via ChatProviderResolver).
 *
 * Retrieves live, cited research answers for open-source disruption evidence
 * queries. Provider/model come from config('services.ai.provider') /
 * per-feature overrides (AI_PROVIDER, FREELLMAPI_MODEL, NVIDIA_MODEL in
 * .env). Research prompts are generic, so when the selected provider has
 * no key the other provider is tried (e.g. NVIDIA key missing -> local
 * FreeLLMAPI gateway). The "fusion" gateway model gets a 240s timeout
 * floor from the resolver instead of the usual fast-fail budget.
 *
 * Engine failures are reported, not hidden — callers get a plain array with
 * an 'error' key when the API is unreachable or misconfigured.
 */
class NvidiaResearcher
{
    private const TIMEOUT_SECONDS = 30;

    private const DEFAULT_MODEL = 'nvidia/nemotron-3-ultra-550b-a55b';

    public function __construct(
        private ?ChatProviderResolver $resolver = null,
    ) {}

    /**
     * Research a query and return cited results as plain arrays.
     *
     * @return array{results: array<array<string, mixed>>, error: string|null, model: string|null}
     */
    public function research(string $query): array
    {
        // Pass query through feature config for complexity analysis
        $featureConfig = ['query' => $query];
        
        $resolved = ($this->resolver ?? app(ChatProviderResolver::class))->resolve(
            feature: 'nvidia',
            defaultModel: trim((string) config('services.nvidia.model', '')) !== ''
                ? (string) config('services.nvidia.model')
                : self::DEFAULT_MODEL,
            defaultTimeout: self::TIMEOUT_SECONDS,
            allowFallback: true,
            freellmapiModel: null,
            featureConfig: $featureConfig,
        );
        $key = $resolved['key'];
        $baseUrl = $resolved['base_url'];
        $model = $resolved['model'];
        $provider = $resolved['provider'];

        if ($key === '') {
            return [
                'results' => [],
                'error' => 'NVIDIA_API_KEY not configured — set it in .env (or configure FREELLMAPI_API_KEY for the local gateway)',
                'model' => $model,
            ];
        }

        try {
            $response = Http::timeout($resolved['timeout'])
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
                    'title' => 'Research — '.$query,
                    'content' => $content,
                    'snippet' => substr($content, 0, 300),
                    'citations' => $citations,
                    'source' => ($provider === ChatProviderResolver::PROVIDER_FREELLMAPI ? 'FreeLLMAPI ('.$model.')' : 'NVIDIA NIM ('.$model.')'),
                    'engine' => $provider,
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
