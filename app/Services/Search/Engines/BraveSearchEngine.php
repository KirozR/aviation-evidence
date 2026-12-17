<?php

namespace App\Services\Search\Engines;

use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Brave Search API adapter (independent index, only when
 * BRAVE_SEARCH_API_KEY configured; free tier 2,000 queries/month).
 */
class BraveSearchEngine implements SearchEngineInterface
{
    public function __construct(
        protected string $key
    ) {}

    public function getName(): string
    {
        return 'Brave Search';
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
        ?SearchQueryPlan $plan = null
    ): array {
        $termsPhrase = $plan !== null ? trim(implode(' ', $plan->terms)) : '';
        if ($countryMode) {
            $query = "{$countryName} airports ".($termsPhrase !== '' ? $termsPhrase : 'strike disruption closure').' news';
        } else {
            $query = "{$corePhrase} ".($termsPhrase !== '' ? "{$termsPhrase} " : '').'strike disruption closure weather news';
        }

        $response = Http::timeout(10)->connectTimeout(3)
            ->withHeaders([
                'Accept' => 'application/json',
                'Accept-Encoding' => 'gzip',
                'X-Subscription-Token' => $this->key,
            ])
            ->get('https://api.search.brave.com/res/v1/web/search', [
                'q' => $query,
                'count' => 20,
                'search_lang' => 'en',
                'country' => 'GB',
            ]);

        $response->throw();
        $items = $response->json('web.results', []);
        if (! is_array($items)) {
            throw new \RuntimeException('Unexpected Brave Search response');
        }

        $results = [];
        foreach (array_slice($items, 0, 20) as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $pageAge = $item['page_age'] ?? null;
            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Brave Search',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item['description'] ?? ''))),
                'date' => $pageAge ? Carbon::parse((string) $pageAge)->toDateString() : null,
                'engine' => 'Brave Search',
            ];
        }

        return $results;
    }
}
