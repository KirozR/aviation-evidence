<?php

namespace App\Services\Search\Engines;

use App\Services\Search\DisplayOnlySources;
use App\Services\Search\Engines\Concerns\BoundsHttpTimeout;
use App\Services\Search\Engines\DisplayOnlySearchEngineInterface;
use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Brave Search API adapter (independent index, only when
 * BRAVE_SEARCH_API_KEY configured).
 *
 * Current vendor pricing (checked 2026-12-18): $5 per 1,000 requests with
 * $5 in free credits every month (~1,000 requests) and 50 queries/second
 * capacity. The old 2,000/month free-tier description is outdated.
 *
 * Planned questions pass their date range as Brave's freshness operator
 * (YYYY-MM-DDtoYYYY-MM-DD) and preserve direct publisher URLs/domains.
 * The country-scope probe is not implemented here: this adapter returns
 * only primary results and never tags rows as scopeProbe.
 *
 * Terms compliance: retaining Brave Search API data is prohibited without
 * storage rights. Rows are tagged displayOnly/saveable=false and are shown
 * only in the live response; LiveSearchService never caches, reports, logs,
 * learns trust from or saves Brave rows.
 */
class BraveSearchEngine implements SearchEngineInterface, DisplayOnlySearchEngineInterface
{
    use BoundsHttpTimeout;

    private const Endpoint = 'https://api.search.brave.com/res/v1/web/search';

    private const ResultCount = 20;

    private const DefaultCountry = 'GB';

    private const DefaultSearchLang = 'en';

    public function __construct(
        protected string $key
    ) {}

    public function getName(): string
    {
        return 'Brave Search';
    }

    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, dateMissing: bool, engine: string}>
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

        $params = [
            'q' => $query,
            'count' => self::ResultCount,
            'country' => self::DefaultCountry,
            'search_lang' => self::DefaultSearchLang,
        ];
        $freshness = $this->freshness($plan, $date);
        if ($freshness !== null) {
            $params['freshness'] = $freshness;
        }

        $timeout = $this->boundedHttpTimeout($timeoutSeconds, 10);
        try {
            $response = Http::timeout($timeout)->connectTimeout(min(3, $timeout))
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Accept-Encoding' => 'gzip',
                    'X-Subscription-Token' => $this->key,
                ])
                ->get(self::Endpoint, $params);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('Brave Search request failed: '.$e->getMessage(), 0, $e);
        }

        if ($response->status() === 429) {
            throw new \RuntimeException('Brave Search rate limit reached (HTTP 429).');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new \RuntimeException("Brave Search request was rejected (HTTP {$response->status()}); check BRAVE_SEARCH_API_KEY.");
        }
        if (! $response->successful()) {
            throw new \RuntimeException("Brave Search returned HTTP {$response->status()}.");
        }

        $decoded = json_decode($response->body(), true);
        if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE || $decoded === [] || array_is_list($decoded)) {
            throw new \RuntimeException('Unexpected Brave Search response');
        }
        $web = $decoded['web'] ?? null;
        if (! is_array($web) || $web === [] || array_is_list($web) || ! isset($web['results']) || ! is_array($web['results'])) {
            throw new \RuntimeException('Unexpected Brave Search response');
        }

        $results = [];
        foreach (array_slice($web['results'], 0, self::ResultCount) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?: ''));
            if (! in_array($scheme, ['http', 'https'], true)) {
                continue;
            }
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
            $publishedDate = $this->parsePageAge($item['page_age'] ?? null);
            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Brave Search',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item['description'] ?? ''))),
                'date' => $publishedDate,
                'dateMissing' => $publishedDate === null,
                'engine' => 'Brave Search',
                'displayOnly' => true,
                'saveable' => false,
                'displayOnlyNotice' => DisplayOnlySources::BraveNotice,
            ];
        }

        return $results;
    }

    /**
     * Brave freshness operator for the planned date range (inclusive), or
     * the legacy single-date search. Null when the search has no date.
     */
    private function freshness(?SearchQueryPlan $plan, ?string $date): ?string
    {
        $from = $plan !== null ? $plan->dateFrom : $date;
        $to = $plan !== null ? ($plan->dateTo ?: $plan->dateFrom) : $date;
        if ($from === null || trim($from) === '') {
            return null;
        }
        $to = $to !== null && trim($to) !== '' ? $to : $from;

        try {
            $start = Carbon::parse($from)->startOfDay();
            $end = Carbon::parse($to)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        return $start->toDateString().'to'.$end->toDateString();
    }

    private function parsePageAge(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
