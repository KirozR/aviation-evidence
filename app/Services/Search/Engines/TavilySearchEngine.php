<?php

namespace App\Services\Search\Engines;

use App\Services\Search\Engines\Concerns\BoundsHttpTimeout;
use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Tavily Search API adapter (independent index, only when
 * TAVILY_API_KEY configured).
 *
 * Current vendor pricing (checked 2026-12-18):
 * - Free tier: 1,000 credits/month, 1 request/second
 * - Paid plans start at $1 for 10,000 credits
 *
 * Tavily provides source URLs and dates directly, making it suitable
 * for evidence gathering with proper temporal attribution.
 *
 * Query format: event phrase with date range for freshness filtering.
 * Results tagged saveable=true (potential EoC evidence).
 *
 * API params (verified 2026-12-18): topic=general, start_date/end_date
 * (YYYY-MM-DD), include_published_date=true, filter_by_published_date=false.
 * Missing dates remain dateMissing=true (never fabricated).
 */
class TavilySearchEngine implements SearchEngineInterface
{
    use BoundsHttpTimeout;

    private const Endpoint = 'https://api.tavily.com/search';

    private const ResultCount = 10;

    public function __construct(
        protected string $key
    ) {}

    public function getName(): string
    {
        return 'Tavily';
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
            'query' => $query,
            'topic' => 'general',
            'include_published_date' => true,
            'filter_by_published_date' => false,
        ];

        $dates = $this->dateRange($plan, $date);
        if ($dates !== null) {
            $params['start_date'] = $dates['start'];
            $params['end_date'] = $dates['end'];
        }

        $timeout = $this->boundedHttpTimeout($timeoutSeconds, 10);
        try {
            $response = Http::timeout($timeout)->connectTimeout(min(3, $timeout))
                ->withHeaders([
                    'Accept' => 'application/json',
                ])
                ->withToken($this->key, 'Bearer')
                ->post(self::Endpoint, $params);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('Tavily request failed: '.$e->getMessage(), 0, $e);
        }

        if ($response->status() === 429) {
            throw new \RuntimeException('Tavily rate limit reached (HTTP 429).');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new \RuntimeException("Tavily request was rejected (HTTP {$response->status()}); check TAVILY_API_KEY.");
        }
        if (! $response->successful()) {
            throw new \RuntimeException("Tavily returned HTTP {$response->status()}.");
        }

        $decoded = $response->json();
        if (! is_array($decoded) || ! isset($decoded['results']) || ! is_array($decoded['results'])) {
            throw new \RuntimeException('Unexpected Tavily response');
        }

        $results = [];
        foreach (array_slice($decoded['results'], 0, self::ResultCount) as $item) {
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
            $publishedDate = $this->parseDate($item);

            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Tavily',
                'domain' => $host,
                'snippet' => trim((string) ($item['content'] ?? ($item['snippet'] ?? ''))),
                'date' => $publishedDate,
                'dateMissing' => $publishedDate === null,
                'engine' => 'Tavily',
            ];
        }

        return $results;
    }

    /**
     * Returns ['start' => 'YYYY-MM-DD', 'end' => 'YYYY-MM-DD'] for Tavily
     * start_date/end_date params, or null when the search has no date.
     */
    private function dateRange(?SearchQueryPlan $plan, ?string $date): ?array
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

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    private function parseDate(array $item): ?string
    {
        $publishedDate = $item['published_date'] ?? null;
        if (is_string($publishedDate) && trim($publishedDate) !== '') {
            try {
                return Carbon::parse($publishedDate)->toDateString();
            } catch (\Throwable) {
                // Fall through to check created_at
            }
        }

        $createdAt = $item['created_at'] ?? null;
        if (is_string($createdAt) && trim($createdAt) !== '') {
            try {
                return Carbon::parse($createdAt)->toDateString();
            } catch (\Throwable) {
                // Date parsing failed
            }
        }

        return null;
    }
}
