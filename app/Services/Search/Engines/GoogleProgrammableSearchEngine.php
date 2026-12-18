<?php

namespace App\Services\Search\Engines;

use App\Services\Search\Engines\Concerns\BoundsHttpTimeout;
use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Google Programmable Search adapter (only when GOOGLE_SEARCH_API_KEY +
 * GOOGLE_SEARCH_CX configured).
 *
 * Deprecated: Google's Custom Search JSON API is closed to new customers
 * and existing customers can use it only until 1 January 2027. Do not
 * enable this for new deployments; Brave Search is the supported optional
 * second engine.
 */
class GoogleProgrammableSearchEngine implements SearchEngineInterface
{
    use BoundsHttpTimeout;

    public function __construct(
        protected string $key,
        protected string $cx
    ) {}

    public function getName(): string
    {
        return 'Google Search';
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
            $query = "{$countryName} airports ".($termsPhrase !== '' ? $termsPhrase : 'strike disruption closure').' news';
        } else {
            $query = "{$corePhrase} ".($termsPhrase !== '' ? "{$termsPhrase} " : '').'strike disruption closure weather news';
        }

        $timeout = $this->boundedHttpTimeout($timeoutSeconds, 10);
        $response = Http::timeout($timeout)->connectTimeout(min(3, $timeout))
            ->withHeaders(['Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('https://www.googleapis.com/customsearch/v1', [
                'key' => $this->key,
                'cx' => $this->cx,
                'q' => $query,
                'num' => 10,
                'hl' => 'en',
                'safe' => 'off',
            ]);

        $response->throw();
        $items = $response->json('items', []);
        if (! is_array($items)) {
            throw new \RuntimeException('Unexpected Google Search response');
        }

        $results = [];
        foreach ($items as $item) {
            $url = trim((string) ($item['link'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $published = $item['pagemap']['metatags'][0]['article:published_time']
                ?? $item['pagemap']['metatags'][0]['date']
                ?? null;
            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Google Search',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item['snippet'] ?? ''))),
                'date' => $published ? Carbon::parse((string) $published)->toDateString() : null,
                'engine' => 'Google Search',
            ];
        }

        return $results;
    }
}
