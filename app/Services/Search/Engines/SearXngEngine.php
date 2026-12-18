<?php

namespace App\Services\Search\Engines;

use App\Services\Search\Engines\Concerns\BoundsHttpTimeout;
use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Self-hosted SearXNG metasearch adapter (only when SEARXNG_URL configured).
 * Widens retrieval across the instance's engines; every candidate still
 * passes the same tier/English/relevance verification.
 */
class SearXngEngine implements SearchEngineInterface
{
    use BoundsHttpTimeout;

    public function __construct(
        protected string $baseUrl
    ) {}

    public function getName(): string
    {
        return 'SearXNG';
    }

    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string}>
     */
    public function search(
        string $corePhrase,
        string $code,
        ?string $date,
        ?string $countryName,
        bool $countryMode,
        ?SearchQueryPlan $plan = null,
        ?int $timeoutSeconds = null
    ): array {
        $termsPhrase = $plan !== null ? trim(implode(' ', $plan->terms)) : '';
        if ($countryMode) {
            $query = "{$corePhrase} airports ".($termsPhrase !== '' ? $termsPhrase : 'strike disruption closure');
        } else {
            $query = "{$corePhrase} ".($termsPhrase !== '' ? "{$termsPhrase} " : '').'strike closure disruption weather';
        }

        $timeout = $this->boundedHttpTimeout($timeoutSeconds, 10);
        $response = Http::timeout($timeout)->connectTimeout(min(3, $timeout))
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
            ->get(rtrim($this->baseUrl, '/').'/search', [
                'q' => $query,
                'format' => 'json',
                'language' => 'en',
            ]);

        $response->throw();
        $hits = $response->json('results', []);
        if (! is_array($hits)) {
            throw new \RuntimeException('Unexpected SearXNG response');
        }

        $results = [];
        foreach (array_slice($hits, 0, 25) as $hit) {
            $url = trim((string) ($hit['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $published = $hit['publishedDate'] ?? null;
            $results[] = [
                'title' => trim((string) ($hit['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'SearXNG',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($hit['content'] ?? ''))),
                'date' => $published ? Carbon::parse((string) $published)->toDateString() : null,
                'engine' => 'SearXNG',
            ];
        }

        return $results;
    }
}
