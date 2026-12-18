<?php

namespace App\Services\Search;

use App\Models\CourtSource;
use App\Services\Research\PerplexityDecider;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Court-decision discovery helper.
 *
 * Reuses the same search engines as LiveSearchService (Google News, SearXNG,
 * Google Programmable Search, Brave Search) so court websites / case reports
 * can be fed into the CourtDecision table. PerplexityDecider is used to
 * classify each candidate as a genuine court decision vs. unrelated coverage.
 *
 * Time budget: this service runs inside a normal web request, where PHP's
 * max_execution_time (30s by default) kills the whole page if external calls
 * stack up. Every HTTP call here therefore gets a timeout bounded by the
 * remaining budget (SEARCH_BUDGET_SECONDS), the number of court sources
 * queried and decider attempts are capped, and engines short-circuit on the
 * first results instead of all being called.
 */
class CourtDecisionSearchService
{
    /** Hard cap on seconds spent on external calls within one search(). */
    private const SEARCH_BUDGET_SECONDS = 18;

    /** How many registered court sources to query at most (after dedupe). */
    private const MAX_SOURCES_TO_QUERY = 3;

    /** How many candidates to send to the (slow, remote) decider at most. */
    private const MAX_CLASSIFY_ATTEMPTS = 3;

    /** Stop starting new decider calls after this many seconds elapsed. */
    private const CLASSIFY_DEADLINE_SECONDS = 12;

    public function __construct(
        ?LiveSearchService $liveSearch = null,
        ?PerplexityDecider $decider = null
    ) {
        $this->liveSearch = $liveSearch ?? app(LiveSearchService::class);
        $this->decider = $decider ?? app(PerplexityDecider::class);
    }

    private LiveSearchService $liveSearch;

    private PerplexityDecider $decider;

    /**
     * Search courts websites for decisions related to a query and return
     * candidates classified by the decider.
     *
     * @param  string|null  $jurisdiction  Filter by EC261, UK261, or null for all
     * @param  string|null  $countryCode  ISO country code for country-specific searches
     * @param  string|null  $onlyDomain  Restrict site: queries to this one domain (quick-add flow)
     * @return array<string, mixed>
     */
    public function search(string $query, ?string $jurisdiction = null, ?string $countryCode = null, bool $useCourtSources = true, ?string $onlyDomain = null): array
    {
        $startedAt = microtime(true);
        $results = [];
        $engineUsed = [];

        // 1. If using court sources, search via site: domain queries first
        if ($useCourtSources && $query !== '') {
            $courtSources = $jurisdiction
                ? CourtSource::activeForJurisdiction($jurisdiction)
                : CourtSource::activeForJurisdiction(null);

            if ($onlyDomain !== null && trim($onlyDomain) !== '') {
                $needle = strtolower(trim($onlyDomain));
                $courtSources = $courtSources->filter(
                    fn ($source) => strtolower($source->getDomainForSearch()) === $needle
                );
            }

            // Dedupe by domain (the same site may be registered twice), prefer
            // exact-jurisdiction matches, then the most recently added sources
            // (quick-add should be searched first), and cap the count: each
            // source costs at least one external HTTP call.
            $courtSources = $courtSources
                ->unique(fn ($source) => strtolower($source->getDomainForSearch()))
                ->sortByDesc(fn ($source) => [
                    $jurisdiction !== null && $source->jurisdiction === $jurisdiction ? 1 : 0,
                    (int) $source->id,
                ])
                ->take(self::MAX_SOURCES_TO_QUERY);

            foreach ($courtSources as $source) {
                if ($this->remainingSeconds($startedAt) < 3) {
                    break;
                }

                $domain = $source->getDomainForSearch();
                $siteQuery = 'site:'.$domain.' '.$query;
                $siteResults = $this->searchViaSiteQuery($siteQuery, $source->court_name, $startedAt);

                if (! empty($siteResults)) {
                    foreach ($siteResults as $i => $result) {
                        $siteResults[$i]['court_source'] = $source->court_name;
                        $siteResults[$i]['domain'] = $domain;
                    }
                    $results = array_merge($results, $siteResults);
                    $engineUsed['Court Sources'] = true;
                }

                // Cap results for cost/time efficiency
                if (count($results) >= 10) {
                    break;
                }
            }
        }

        // 2. Fall back to one general Google News query if no court source
        //    results. (Previously this delegated to LiveSearchService, which
        //    treats its first argument as an airport code — firing 5 queries
        //    with the jurisdiction string misused as a date — and could take
        //    far longer than the request time limit allows.)
        if (empty($results) && $this->remainingSeconds($startedAt) >= 4) {
            $results = $this->googleNewsWithSite($query, '', $startedAt, 6);
            if (! empty($results)) {
                $engineUsed['Google News'] = true;
            }
        }

        // Deduplicate results
        $results = $this->dedupeResults($results);

        // Filter to results that look like court decisions.
        $courtLike = [];
        foreach ($results as $r) {
            $text = strtolower(($r['title'] ?? '').' '.($r['snippet'] ?? '').' '.($r['domain'] ?? ''));
            if (preg_match('/\b(court|judgment|judgement|decisão|decisión|tribunal|case|decision|ruling|judgment\s+of|judgment\s+from)\b/', $text)) {
                $courtLike[] = $r;
            }
        }

        // Use PerplexityDecider to classify each candidate. Attempts are
        // capped and stop on the first decider error (e.g. API unreachable):
        // retrying a failing remote classifier for every candidate is what
        // used to blow the PHP execution-time limit.
        $decisions = [];
        $attempts = 0;
        foreach ($courtLike as $candidateIndex => $candidate) {
            if ($attempts >= self::MAX_CLASSIFY_ATTEMPTS) {
                break;
            }
            if ($this->elapsedSeconds($startedAt) > self::CLASSIFY_DEADLINE_SECONDS) {
                break;
            }
            $attempts++;

            $state = trim(($candidate['title'] ?? '').' '.($candidate['snippet'] ?? ''));
            $questions = [
                'is_court_decision' => [
                    'type' => 'noul',
                    'instructions' => 'Is this a genuine court decision about a flight disruption (EC261/UK261)?',
                    'criteria' => [
                        'true' => 'The text describes a court judgment or tribunal decision about an air passenger rights claim.',
                        'false' => 'The text is news coverage, commentary, or unrelated content.',
                    ],
                ],
                'jurisdiction' => [
                    'type' => 'choice',
                    'instructions' => 'Which jurisdiction does this decision belong to?',
                    'criteria' => [
                        'EC261' => 'European Union regulation EC 261/2004',
                        'UK261' => 'UK Air Passenger Rights (UK261)',
                        'other' => 'Another jurisdiction or unclear',
                    ],
                ],
            ];
            $result = $this->decider->decide($state, $questions);

            if (($result['error'] ?? null) !== null) {
                // Classifier unavailable/slow: keep the found candidates as
                // unverified leads (prob 0) instead of hiding them entirely.
                // The results page already labels live results unverified and
                // a human decides whether to save each one.
                foreach (array_slice($courtLike, $candidateIndex) as $remaining) {
                    if (count($decisions) >= 10) {
                        break;
                    }
                    $decisions[] = [
                        'candidate' => $remaining,
                        'is_court_decision_prob' => 0.0,
                        'jurisdiction' => $jurisdiction,
                        'model' => $result['model'] ?? null,
                    ];
                }

                break;
            }

            $answers = $result['answers'] ?? [];
            $prob = (float) ($answers['is_court_decision']['noul'] ?? 0);
            if ($prob >= 0.5) {
                $decisions[] = [
                    'candidate' => $candidate,
                    'is_court_decision_prob' => $prob,
                    'jurisdiction' => $answers['jurisdiction']['choice'] ?? null,
                    'model' => $result['model'],
                ];
            }
        }

        return [
            'query' => $query,
            'jurisdiction' => $jurisdiction,
            'countryCode' => $countryCode,
            'candidates' => $courtLike,
            'decisions' => $decisions,
            'total' => count($decisions),
            'timedOut' => $this->remainingSeconds($startedAt) <= 0,
        ];
    }

    /**
     * Search via site: domain query using available search engines.
     * Engines are tried in order and the first non-empty result wins, so a
     * working engine does not also pay for every slower fallback.
     */
    protected function searchViaSiteQuery(string $query, string $courtName, float $startedAt): array
    {
        // Try Google Search API first if configured
        $googleSearchKey = trim((string) config('services.google_search.key', ''));
        $googleSearchCx = trim((string) config('services.google_search.cx', ''));
        if ($googleSearchKey !== '' && $googleSearchCx !== '' && $this->remainingSeconds($startedAt) >= 2) {
            $results = $this->googleSearchWithSite($googleSearchKey, $googleSearchCx, $query, $courtName, $this->boundedTimeout($startedAt, 8));
            if (! empty($results)) {
                return $results;
            }
        }

        // Try SearXNG if configured
        $searxngUrl = rtrim((string) config('services.searxng.url', ''), '/');
        if ($searxngUrl !== '' && $this->remainingSeconds($startedAt) >= 2) {
            $results = $this->searxngWithSite($searxngUrl, $query, $courtName, $this->boundedTimeout($startedAt, 8));
            if (! empty($results)) {
                return $results;
            }
        }

        // Try Brave Search if configured
        $braveSearchKey = trim((string) config('services.brave_search.key', ''));
        if ($braveSearchKey !== '' && $this->remainingSeconds($startedAt) >= 2) {
            $results = $this->braveSearchWithSite($braveSearchKey, $query, $courtName, $this->boundedTimeout($startedAt, 8));
            if (! empty($results)) {
                return $results;
            }
        }

        // Fallback: Google News RSS (supports site: operator)
        if ($this->remainingSeconds($startedAt) >= 2) {
            return $this->googleNewsWithSite($query, $courtName, $startedAt, 6);
        }

        return [];
    }

    private function elapsedSeconds(float $startedAt): float
    {
        return microtime(true) - $startedAt;
    }

    private function remainingSeconds(float $startedAt): float
    {
        return self::SEARCH_BUDGET_SECONDS - $this->elapsedSeconds($startedAt);
    }

    /**
     * Timeout for the next HTTP call: at most $maxSeconds, but never beyond
     * the remaining overall budget (and at least 1s so the call is attempted).
     */
    private function boundedTimeout(float $startedAt, int $maxSeconds): int
    {
        return max(1, (int) min($maxSeconds, floor($this->remainingSeconds($startedAt))));
    }

    /**
     * Google Search API with site: operator.
     */
    protected function googleSearchWithSite(string $key, string $cx, string $query, string $courtName, int $timeout = 6): array
    {
        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(3, $timeout))
                ->withHeaders(['Accept-Language' => 'en-GB,en;q=0.9'])
                ->get('https://www.googleapis.com/customsearch/v1', [
                    'key' => $key,
                    'cx' => $cx,
                    'q' => $query,
                    'num' => 10,
                    'hl' => 'en',
                    'safe' => 'off',
                ]);
        } catch (\Throwable $e) {
            Log::warning('Google Custom Search request failed (falling back to other engines)', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! $response->successful()) {
            // Deprecated: Google Custom Search JSON API is closed to new
            // customers and ends for existing customers on 2027-01-01. HTTP
            // 403 usually means the existing daily quota is exhausted. Fall
            // through to the next engine instead of failing the search.
            Log::warning('Google Custom Search returned HTTP '.$response->status().' (falling back to other engines)', [
                'status' => $response->status(),
                'detail' => substr($response->body(), 0, 300),
            ]);

            return [];
        }

        $items = $response->json('items', []);
        $results = [];
        foreach ($items as $item) {
            $url = trim((string) ($item['link'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Google Search',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item['snippet'] ?? ''))),
                'engine' => 'Google Search (site:)',
                'court_source' => $courtName,
            ];
        }

        return $results;
    }

    /**
     * SearXNG search with site: operator.
     */
    protected function searxngWithSite(string $baseUrl, string $query, string $courtName, int $timeout = 6): array
    {
        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(3, $timeout))
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
                ->get($baseUrl.'/search', [
                    'q' => $query,
                    'format' => 'json',
                    'language' => 'en',
                ]);
        } catch (\Throwable $e) {
            // Connection failure, return empty results
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $hits = $response->json('results', []);
        if (! is_array($hits)) {
            return [];
        }

        $results = [];
        foreach (array_slice($hits, 0, 10) as $hit) {
            $url = trim((string) ($hit['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $results[] = [
                'title' => trim((string) ($hit['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'SearXNG',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($hit['content'] ?? ''))),
                'engine' => 'SearXNG (site:)',
                'court_source' => $courtName,
            ];
        }

        return $results;
    }

    /**
     * Brave Search API with site: operator.
     */
    protected function braveSearchWithSite(string $key, string $query, string $courtName, int $timeout = 6): array
    {
        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(3, $timeout))
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Accept-Encoding' => 'gzip',
                    'X-Subscription-Token' => $key,
                ])
                ->get('https://api.search.brave.com/res/v1/web/search', [
                    'q' => $query,
                    'count' => 10,
                    'search_lang' => 'en',
                    'country' => 'GB',
                ]);
        } catch (\Throwable $e) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $items = $response->json('web.results', []);
        if (! is_array($items)) {
            return [];
        }

        $results = [];
        foreach (array_slice($items, 0, 10) as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST) ?: '';
            $results[] = [
                'title' => trim((string) ($item['title'] ?? '')),
                'url' => $url,
                'source' => $host !== '' ? $host : 'Brave Search',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item['description'] ?? ''))),
                'engine' => 'Brave Search (site:)',
                'court_source' => $courtName,
            ];
        }

        return $results;
    }

    /**
     * Google News RSS with site: operator (fallback when no API keys configured).
     */
    protected function googleNewsWithSite(string $query, string $courtName, float $startedAt, int $timeout = 6): array
    {
        $timeout = $this->boundedTimeout($startedAt, $timeout);

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(3, $timeout))
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                    'Accept-Language' => 'en-GB,en;q=0.9',
                ])
                ->get('https://news.google.com/rss/search', [
                    'q' => $query,
                    'hl' => 'en-GB',
                    'gl' => 'GB',
                    'ceid' => 'GB:en',
                ]);
        } catch (\Throwable $e) {
            // Network error, return empty results
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        return $this->parseGoogleRss($response->body(), $courtName);
    }

    /**
     * Parse Google News RSS response.
     */
    protected function parseGoogleRss(string $body, string $courtName = ''): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            return [];
        }

        if (! isset($xml->channel->item)) {
            return [];
        }

        $results = [];
        foreach ($xml->channel->item as $item) {
            $sourceUrl = isset($item->source) ? trim((string) ($item->source['url'] ?? '')) : '';
            $url = trim((string) ($item->link ?? ''));
            if ($url === '') {
                continue;
            }
            $host = $sourceUrl !== '' ? (parse_url($sourceUrl, PHP_URL_HOST) ?: '') : '';

            $results[] = [
                'title' => trim((string) $item->title),
                'url' => $url,
                'source' => isset($item->source) ? trim((string) $item->source) : 'Google News',
                'domain' => $host,
                'snippet' => trim(strip_tags((string) ($item->description ?? ''))),
                'date' => isset($item->pubDate) ? Carbon::parse((string) $item->pubDate)->toDateString() : null,
                'engine' => 'Google News RSS (site:)',
                'court_source' => $courtName,
            ];
        }

        return $results;
    }

    /**
     * Deduplicate results by URL.
     */
    protected function dedupeResults(array $results): array
    {
        $seen = [];
        $unique = [];
        foreach ($results as $result) {
            $key = rtrim(trim($result['url'] ?? ''), '/');
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $result;
        }

        return $unique;
    }
}
