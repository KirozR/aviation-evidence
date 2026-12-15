<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use App\Services\Research\PerplexityDecider;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Live, key-less web search for disruption evidence at an airport
 * (airport mode) or country-wide (country mode: no airport, a country
 * is searched instead).
 *
 * Model (retrieve -> verify -> rank), mirroring how answer engines work:
 *  1. Retrieve candidates from engines that work server-side:
 *     Google News RSS with widened plain-word queries (quoted/OR syntax
 *     breaks its date operators) always runs. Optional key-gated engines
 *     widen retrieval when configured: self-hosted SearXNG (SEARXNG_URL,
 *     free/open-source metasearch), official Google Programmable Search
 *     (GOOGLE_SEARCH_API_KEY + GOOGLE_SEARCH_CX, free 100 queries/day),
 *     and Brave Search API (BRAVE_SEARCH_API_KEY, free 2,000/month).
 *     Wikipedia was removed by product decision (encyclopedia entries are
 *     not disruption evidence). Bing News RSS / GDELT / DuckDuckGo were
 *     tested and rejected: redirect-only links and rail-strike junk
 *     (Bing), HTTP 429 rate limits (GDELT), bot-walls (DuckDuckGo).
 *  2. Verify each candidate: source must be Official / Reputable / Local
 *     news (including domains learned into trusted_domains from verified
 *     imports and human-confirmed saves), English, about the searched
 *     airport or country, with an event category present (strike,
 *     closure/ground stop, disruption, weather, ATC, security, political,
 *     technical). Wikipedia domains are always excluded.
 *  3. Rank by relevance score, source tier, and date proximity.
 *
 * Results are merged with the local EoC database and court decisions and
 * summarised by a transparent rule-based analysis. Engine failures are
 * reported, not hidden. Payloads contain plain arrays only (cache-safe).
 */
class LiveSearchService
{
    private const CACHE_MINUTES = 30;

    public function __construct(
        ?PerplexityDecider $decider = null
    ) {
        $this->decider = $decider ?? app(PerplexityDecider::class);
    }

    private PerplexityDecider $decider;

    /**
     * @return array<string, mixed>
     */
    public function search(string $airportCode = '', ?string $date = null, bool $refresh = false, ?string $countryCode = null): array
    {
        $code = strtoupper(trim($airportCode));
        $countryMode = $code === '';
        $cacheKey = 'live-search:v4:'.sha1($code.'|'.strtoupper(trim((string) $countryCode)).'|'.($date ?? 'all'));

        if (! $refresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $airport = $code !== '' ? Airport::where('iata_code', $code)->with('country')->first() : null;

        $country = $countryCode
            ? Country::where('code', strtoupper(trim($countryCode)))->first()
            : ($airport?->country);
        $countryName = $country?->name;
        $airportName = $airport?->name ?? ($countryMode ? (string) $countryName : $code);
        $corePhrase = $code !== '' ? $this->corePhrase($airportName, $code) : (string) $countryName;
        $countryAirportCodes = ($countryMode && $country)
            ? Airport::where('country_id', $country->id)->pluck('iata_code')->all()
            : [];

        $localEvents = $this->localEvents($code, $date, $airport, $country);

        $results = [];
        $errors = [];

        $engines = [
            'Google News' => fn () => $this->googleNews($corePhrase, $code, $date, $countryName, $countryMode),
        ];

        $searxngUrl = rtrim((string) config('services.searxng.url', ''), '/');
        if ($searxngUrl !== '') {
            $engines['SearXNG'] = fn () => $this->searxng($searxngUrl, $corePhrase, $countryMode);
        }

        $googleSearchKey = trim((string) config('services.google_search.key', ''));
        $googleSearchCx = trim((string) config('services.google_search.cx', ''));
        if ($googleSearchKey !== '' && $googleSearchCx !== '') {
            $engines['Google Search'] = fn () => $this->googleSearch($googleSearchKey, $googleSearchCx, $corePhrase, $countryName, $countryMode);
        }

        $braveSearchKey = trim((string) config('services.brave_search.key', ''));
        if ($braveSearchKey !== '') {
            $engines['Brave Search'] = fn () => $this->braveSearch($braveSearchKey, $corePhrase, $countryName, $countryMode);
        }

        foreach ($engines as $engine => $run) {
            try {
                $results = array_merge($results, $run());
            } catch (\Throwable $e) {
                $errors[$engine] = $e->getMessage();
            }
        }

        $results = $this->dedupe($results);
        $filtered = $this->filterAndScore($results, $code, $airportName, $airport?->city, $countryName, $date, $countryMode, $countryAirportCodes);
        $filteredOut = count($results) - count($filtered);
        $results = $filtered;

        $perEngine = array_fill_keys(array_keys($engines), 0);
        foreach ($results as $result) {
            $perEngine[$result['engine']] = ($perEngine[$result['engine']] ?? 0) + 1;
        }

        $payload = [
            'airportCode' => $code,
            'airportName' => $airportName,
            'countryCode' => $country?->code,
            'countryName' => $countryName,
            'countryMode' => $countryMode,
            'date' => $date,
            'results' => $results,
            'totalFound' => count($results),
            'perEngine' => $perEngine,
            'engineErrors' => $errors,
            'filteredOutCount' => $filteredOut,
            'localEvents' => $localEvents,
            'analysis' => $this->analyse($results, $localEvents, $code, $date, $filteredOut, $countryName, $countryMode),
            'searchedAt' => now()->toDateTimeString(),
        ];

        Cache::put($cacheKey, $payload, now()->addMinutes(self::CACHE_MINUTES));

        return $payload;
    }

    private function localEvents(string $code, ?string $date, ?Airport $airport, ?Country $country = null): array
    {
        $query = EocEvent::with(['airport', 'airline', 'country'])
            ->where(function ($q) use ($airport, $code, $country) {
                if ($airport) {
                    $q->orWhere('airport_id', $airport->id);
                    if ($airport->country_id) {
                        $q->orWhere('country_id', $airport->country_id);
                    }
                    $q->orWhere('affected_airports', 'like', '%"'.$code.'"%');
                } elseif ($country) {
                    $q->orWhere('country_id', $country->id);
                }
                $q->orWhere('scope', 'global');
            })
            ->orderByDesc('start_date');

        if ($date) {
            $query->whereRaw('DATE(start_date) <= ?', [$date])
                ->where(function ($q) use ($date) {
                    $q->whereNull('end_date')->orWhereRaw('DATE(end_date) >= ?', [$date]);
                });
        }

        // Plain arrays only: cached payloads must survive serialization.
        return $query->limit(10)->get()->map(fn ($e) => [
            'event_type' => $e->event_type,
            'description' => $e->description,
            'start_date' => $e->start_date?->format('Y-m-d'),
            'end_date' => $e->end_date?->format('Y-m-d'),
            'start_label' => $e->start_date?->format('d M Y'),
            'end_label' => $e->end_date?->format('d M Y'),
            'scope' => $e->scope,
            'source_url' => $e->source_url,
            'source_name' => $e->source_name,
        ])->all();
    }

    /**
     * Short phrase news articles actually use for this airport, e.g.
     * "London Heathrow Airport", "Frankfurt Airport", "Washington Dulles Airport".
     * Full database names like "Frankfurt Main Airport" match nothing in news.
     */
    private function corePhrase(string $airportName, string $code): string
    {
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of', 'main'];
        $tokens = array_values(array_filter(
            preg_split('/[^A-Za-z]+/', $airportName) ?: [],
            fn ($t) => $t !== '' && ! in_array(strtolower($t), $generic, true)
        ));

        if ($tokens === []) {
            return $code.' Airport';
        }

        return implode(' ', array_slice($tokens, 0, 2)).' Airport';
    }

    private function googleNews(string $corePhrase, string $code, ?string $date, ?string $countryName = null, bool $countryMode = false): array
    {
        // Plain words only: Google News RSS ignores/misparses quoted
        // phrases and OR groups together with after:/before: operators.
        $suffix = $date
            ? ' after:'.$date.' before:'.Carbon::parse($date)->addDays(2)->toDateString()
            : '';

        if ($countryMode) {
            $queries = [
                $countryName.' airports strike'.$suffix,
                $countryName.' air traffic control strike'.$suffix,
                $countryName.' flights cancelled disruption'.$suffix,
                $countryName.' airport closed storm'.$suffix,
            ];
        } else {
            $queries = [
                $corePhrase.' ground stop'.$suffix,
                $corePhrase.' strike'.$suffix,
                $code.' ground stop storm'.$suffix,
                $corePhrase.' disruption cancelled flights'.$suffix,
                $corePhrase.' weather closure'.$suffix,
            ];
        }

        $results = [];
        $lastError = null;
        foreach ($queries as $query) {
            try {
                $response = Http::timeout(15)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
                    ->get('https://news.google.com/rss/search', [
                        'q' => $query,
                        'hl' => 'en-GB',
                        'gl' => 'GB',
                        'ceid' => 'GB:en',
                    ]);
                $response->throw();
                $results = array_merge($results, $this->parseGoogleRss($response->body()));
                $lastError = null;
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        if ($results === [] && $lastError !== null) {
            throw $lastError;
        }

        return $results;
    }

    private function parseGoogleRss(string $body): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new \RuntimeException('Unexpected Google News response');
        }

        if (! isset($xml->channel->item)) {
            return [];
        }

        $results = [];
        foreach ($xml->channel->item as $item) {
            $sourceUrl = isset($item->source) ? trim((string) ($item->source['url'] ?? '')) : '';
            $results[] = [
                'title' => trim((string) $item->title),
                'url' => trim((string) $item->link),
                'source' => isset($item->source) ? trim((string) $item->source) : 'Google News',
                'domain' => $sourceUrl !== '' ? (parse_url($sourceUrl, PHP_URL_HOST) ?: '') : '',
                'snippet' => trim(strip_tags((string) ($item->description ?? ''))),
                'date' => isset($item->pubDate) ? Carbon::parse((string) $item->pubDate)->toDateString() : null,
                'engine' => 'Google News',
            ];
        }

        return $results;
    }

    /**
     * Optional self-hosted SearXNG metasearch (only when SEARXNG_URL is
     * configured). Widens retrieval across the instance's engines; every
     * candidate still passes the same tier/English/relevance verification,
     * with learned trusted domains kept at their learned tier.
     */
    private function searxng(string $baseUrl, string $corePhrase, bool $countryMode): array
    {
        $query = $countryMode
            ? $corePhrase.' airports strike disruption closure'
            : $corePhrase.' strike closure disruption weather';

        $response = Http::timeout(20)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
            ->get($baseUrl.'/search', [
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

    /**
     * Optional Google Programmable Search (official Google web results,
     * only when GOOGLE_SEARCH_API_KEY + GOOGLE_SEARCH_CX are configured).
     * Free tier: 100 queries/day. Every candidate still passes the same
     * trusted-source verification as the other engines.
     */
    private function googleSearch(string $key, string $cx, string $corePhrase, ?string $countryName, bool $countryMode): array
    {
        $query = $countryMode
            ? $countryName.' airports strike disruption closure news'
            : $corePhrase.' strike disruption closure weather news';

        $response = Http::timeout(15)
            ->withHeaders(['Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('https://www.googleapis.com/customsearch/v1', [
                'key' => $key,
                'cx' => $cx,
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

    /**
     * Optional Brave Search API (independent index, only when
     * BRAVE_SEARCH_API_KEY is configured). Free tier: 2,000 queries/month.
     * Every candidate still passes the same trusted-source verification.
     */
    private function braveSearch(string $key, string $corePhrase, ?string $countryName, bool $countryMode): array
    {
        $query = $countryMode
            ? $countryName.' airports strike disruption closure news'
            : $corePhrase.' strike disruption closure weather news';

        $response = Http::timeout(15)
            ->withHeaders([
                'Accept' => 'application/json',
                'Accept-Encoding' => 'gzip',
                'X-Subscription-Token' => $key,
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

    private function dedupe(array $results): array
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

    /**
     * Verify and rank candidates: trusted source tier, English, at least
     * one event category, airport/airspace relevance, and (for dated
     * searches) a publication window around the searched date.
     */
    private function filterAndScore(array $results, string $code, string $airportName, ?string $city, ?string $countryName, ?string $date, bool $countryMode = false, array $countryAirportCodes = []): array
    {
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of', 'main'];
        $cityTokens = $city ? array_map('strtolower', preg_split('/[^A-Za-z]+/', $city) ?: []) : [];
        $distinctive = array_values(array_filter(
            array_map('strtolower', preg_split('/[^A-Za-z]+/', $airportName) ?: []),
            fn ($t) => strlen($t) >= 4 && ! in_array($t, $generic, true) && ! in_array($t, $cityTokens, true)
        ));

        $tierBonus = [1 => 40, 2 => 25, 3 => 15, 4 => 5];
        $kept = [];

        foreach ($results as $result) {
            $tier = $this->sourceTier($result['domain'] ?? '', $distinctive);
            $unverified = false;
            if ($tier === null) {
                // Unknown publisher: keep only when location, date and
                // circumstances all match, flagged as an unverified lead.
                $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
                $hasLocation = $code !== '' ? (stripos($text, $code) !== false || stripos($text, (string) $airportName) !== false) : true;
                $hasDate = true;
                if ($date && ! empty($result['date'])) {
                    $days = (int) Carbon::parse($result['date'])->diffInDays(Carbon::parse($date), false);
                    $hasDate = $days >= -7 && $days <= 30;
                }
                $hasCircumstances = $this->eventCategories($text) !== [];
                if (! ($hasLocation && $hasDate && $hasCircumstances)) {
                    continue;
                }
                $tier = [4, 'Unverified'];
                $unverified = true;
            }

            $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
            if ($this->isNonEnglishScript($text)) {
                continue;
            }

            $categories = $this->eventCategories($text);
            if ($categories === []) {
                continue;
            }

            $daysFromSearch = null;
            if ($date && ! empty($result['date'])) {
                $daysFromSearch = (int) Carbon::parse($result['date'])->diffInDays(Carbon::parse($date), false);
                // News may precede the event (warnings) by days or follow
                // it (reporting/follow-ups) for weeks.
                if ($daysFromSearch < -7 || $daysFromSearch > 30) {
                    continue;
                }
            }

            if ($countryMode) {
                // Country-wide search: the result must actually be about
                // this country — a named airport in it, or the country
                // itself in an aviation context. Generic coverage of
                // other countries does not count here.
                $mentionScore = $this->countryMentionScore($text, $countryName, $countryAirportCodes);
                if ($mentionScore === 0) {
                    continue;
                }
            } else {
                $mention = $this->airportMention($text, $code, $distinctive, $cityTokens, $countryName);
                // Generic airport-event coverage (e.g. a regional ground-stop
                // headline that does not name this airport in the snippet)
                // counts, but less than an explicit airport mention.
                $genericScore = preg_match('/\b(airports?|flights?|airspace|air traffic|ground stop|faa)\b/i', $text) ? 30 : 0;
                $mentionScore = max($mention['score'], $genericScore);
                if ($mentionScore === 0) {
                    continue;
                }
            }

            $score = $mentionScore
                + min(30, 10 * count($categories))
                + ($tierBonus[$tier[0]] ?? 0)
                + ($date && $daysFromSearch !== null && abs($daysFromSearch) <= 2 ? 15 : 0);

            if ($score < 40) {
                continue;
            }

            $result['tier'] = $tier[0];
            $result['tierLabel'] = $tier[1];
            $result['score'] = $score;
            $kept[] = $result;
        }

        usort($kept, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($a['tier'] !== $b['tier']) {
                return $a['tier'] <=> $b['tier'];
            }
            if ($a['date'] && $b['date']) {
                return strcmp($b['date'], $a['date']);
            }

            return $a['date'] ? -1 : 1;
        });

        return $kept;
    }

    /**
     * Relevance for country-wide searches: a named airport of the country
     * scores highest; the country name in an aviation context next.
     */
    private function countryMentionScore(string $text, ?string $countryName, array $countryAirportCodes): int
    {
        foreach ($countryAirportCodes as $airportCode) {
            if ($airportCode !== '' && preg_match('/\b'.preg_quote($airportCode, '/').'\b/', $text)) {
                return 50;
            }
        }

        if ($countryName && stripos($text, $countryName) !== false
            && preg_match('/\b(airport\w*|airspace|air traffic|atc|flight\w*|airline\w*|strike\w*|closure\w*|disrupt\w*|cancel\w*|ground stop|nationwide)\b/i', $text)) {
            return 40;
        }

        return 0;
    }

    /**
     * @return array{any: bool, score: int}
     */
    private function airportMention(string $text, string $code, array $distinctive, array $cityTokens, ?string $countryName): array
    {
        $score = 0;

        if (preg_match('/\b'.preg_quote($code, '/').'\b/', $text)) {
            $score = max($score, 50);
        }
        foreach ($distinctive as $token) {
            if (stripos($text, $token) !== false) {
                $score = max($score, 40);
                break;
            }
        }

        $cityMentioned = false;
        foreach ($cityTokens as $token) {
            if (strlen($token) >= 4 && stripos($text, $token) !== false) {
                $cityMentioned = true;
                break;
            }
        }
        if ($cityMentioned && preg_match('/\b(airport|airspace|flight|airline|air traffic|atc)\b/i', $text)) {
            $score = max($score, 25);
        }

        if ($countryName && stripos($text, $countryName) !== false
            && preg_match('/\b(airspace|air traffic|atc|nationwide|country-wide|strike\w*|closure\w*|disrupt\w*|cancel\w*|ground stop)\b/i', $text)) {
            $score = max($score, 25);
        }

        return ['any' => $score > 0, 'score' => $score];
    }

    /**
     * @return list<string>
     */
    private function eventCategories(string $text): array
    {
        $patterns = [
            'strike' => '/\b(strike\w*|walkout\w*|industrial action)\b/i',
            'closure' => '/\b(closure\w*|closed|ground stop\w*|halted|paused)\b/i',
            'disruption' => '/\b(disrupt\w*|cancel\w*|delay\w*)\b/i',
            'weather' => '/\b(storm\w*|weather|snow|fog|flood\w*|hurricane|thunderstorm)\b/i',
            'atc' => '/\b(air traffic|atc)\b/i',
            'security' => '/\b(drone|security|evacuat\w*)\b/i',
            'political' => '/\b(political instability|unrest|protest\w*|demonstration\w*)\b/i',
            'technical' => '/\b(technical|bird strike|medical\w*)\b/i',
        ];

        $found = [];
        foreach ($patterns as $name => $regex) {
            if (preg_match($regex, $text)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /**
     * @return array{0: int, 1: string}|null [tier, label]
     */
    private function sourceTier(string $domain, array $distinctive = []): ?array
    {
        $d = strtolower(preg_replace('/^www\./', '', trim($domain)) ?? '');
        if ($d === '' || $d === 'wikipedia.org' || str_ends_with($d, '.wikipedia.org')) {
            // Wikipedia was removed as a search engine by product decision;
            // never keep Wikipedia results, even via learned domains.
            return null;
        }

        $officialExact = [
            'civilaviationauthority.co.uk', 'caa.co.uk', 'eurocontrol.int',
            'easa.europa.eu', 'eur-lex.europa.eu', 'ec.europa.eu',
            'transport.ec.europa.eu', 'judiciary.uk', 'supremecourt.uk',
            'heathrow.com', 'fraport.com', 'aena.es', 'paris-aeroport.fr',
            'parisaeroports.fr', 'adp.fr', 'schiphol.nl', 'flydulles.com',
        ];
        $airlineOfficial = [
            'ryanair.com', 'airfrance.com', 'klm.com', 'easyjet.com',
            'britishairways.com', 'iberia.com', 'vueling.com', 'finnair.com',
            'flysas.com', 'sasgroup.net', 'swiss.com', 'austrian.com',
            'brusselsairlines.com', 'flytap.com', 'tapportugal.com',
            'aegeanair.com', 'lot.com', 'wizzair.com', 'jet2.com',
            'virginatlantic.com', 'emirates.com', 'qatarairways.com',
            'etihad.com', 'turkishairlines.com',
        ];
        $airportDomain = str_contains($d, 'airport')
            || str_contains($d, 'heathrow')
            || str_starts_with($d, 'fly'.$this->domainToken($distinctive));
        foreach ($distinctive as $token) {
            if (strlen($token) >= 4 && (str_contains($d, $token.'-airport') || $d === $token.'.com')) {
                $airportDomain = true;
                break;
            }
        }
        if (str_ends_with($d, '.gov') || str_ends_with($d, '.gov.uk') || str_ends_with($d, '.gouv.fr')
            || str_ends_with($d, '.europa.eu')
            || in_array($d, $officialExact, true)
            || $airportDomain
            || str_contains($d, 'lufthansa')
            || in_array($d, $airlineOfficial, true)) {
            return [1, 'Official'];
        }

        // Domains learned from verified imports / human-confirmed saves.
        $learned = Cache::remember('trusted-domains-map', 600, fn () => TrustedDomain::pluck('tier', 'domain')->all());
        if (isset($learned[$d])) {
            $ranks = ['Official' => 1, 'Reputable' => 2, 'Local news' => 3];
            if (isset($ranks[$learned[$d]])) {
                return [$ranks[$learned[$d]], $learned[$d]];
            }
        }

        $reputable = [
            'reuters.com', 'apnews.com', 'bbc.com', 'bbc.co.uk', 'dw.com',
            'theguardian.com', 'france24.com', 'euronews.com',
            'independent.co.uk', 'ft.com', 'bloomberg.com', 'skynews.com',
            'itv.com', 'lemonde.fr', 'elpais.com', 'faz.net', 'ansa.it',
            'politico.eu', 'flightglobal.com', 'aerotime.aero',
            'aljazeera.com', 'theweek.com',
            'standard.co.uk', 'irishtimes.com', 'rte.ie', 'welt.de',
            'zeit.de', 'sueddeutsche.de', 'handelsblatt.com', 'spiegel.de',
            'tagesschau.de', 'franceinfo.fr', 'francetvinfo.fr',
            'lefigaro.fr', 'liberation.fr', 'elmundo.es', 'abc.es',
            'repubblica.it', 'corriere.it', 'nos.nl', 'volkskrant.nl',
            'svt.se', 'dn.se', 'yle.fi', 'dr.dk', 'nrk.no',
            'aftenposten.no', 'hs.fi', 'ekathimerini.com',
            'luxtimes.lu', 'rtl.lu', 'today.rtl.lu',
            'nytimes.com', 'wsj.com', 'washingtonpost.com',
            'thetimes.co.uk', 'telegraph.co.uk', 'economist.com', 'pbs.org',
        ];
        if (in_array($d, $reputable, true)) {
            return [2, 'Reputable'];
        }

        $local = [
            'wjla.com', 'fox5dc.com', 'wtop.com', 'nbcwashington.com',
            'baltimoresun.com', 'nj.com', 'latimes.com', 'sfchronicle.com',
            'seattletimes.com', 'dallasnews.com', 'chron.com', 'ajc.com',
            'miamiherald.com', 'startribune.com', 'denverpost.com',
            'azcentral.com', 'bostonglobe.com',
            'manchestereveningnews.co.uk', 'liverpoolecho.co.uk',
            'birminghammail.co.uk', 'chroniclelive.co.uk',
            'dailyrecord.co.uk', 'scotsman.com', 'heraldscotland.com',
            'walesonline.co.uk', 'belfasttelegraph.co.uk',
        ];
        if (in_array($d, $local, true)) {
            return [3, 'Local news'];
        }

        return null;
    }

    private function domainToken(array $distinctive): string
    {
        foreach ($distinctive as $token) {
            if (strlen($token) >= 4) {
                return $token;
            }
        }

        return '';
    }

    private function isNonEnglishScript(string $text): bool
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if (! $letters) {
            return false;
        }
        $nonLatin = preg_match_all('/[\x{0400}-\x{04FF}\x{0590}-\x{05FF}\x{0600}-\x{06FF}\x{0370}-\x{03FF}\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}]/u', $text);

        return ($nonLatin / $letters) > 0.2;
    }

    /**
     * Deterministic analysis of the kept sources: dates, affected
     * airports/countries, scope signals, matching court decisions and a
     * suggested next step. Wording is evidence-bound ("sources mention...")
     * rather than asserting facts the snippets do not support.
     */
    private function analyse(array $results, $localEvents, string $code, ?string $date, int $filteredOut = 0, ?string $countryName = null, bool $countryMode = false): array
    {
        $combined = implode(' ', array_map(fn ($r) => ($r['title'] ?? '').' '.($r['snippet'] ?? ''), $results));

        $dated = array_values(array_filter($results, fn ($r) => ! empty($r['date'])));
        $dates = array_column($dated, 'date');
        sort($dates);

        // Other airports mentioned in the kept sources. Only tokens that
        // were uppercase in the source text count (IATA codes are written
        // in capitals; ordinary words like "the"/"can"/"for" must not match).
        $airportNames = Airport::pluck('name', 'iata_code');
        $stopWords = array_flip(['THE', 'CAN', 'FOR', 'AND', 'ARE', 'WAS', 'WERE', 'HAS', 'HAVE', 'ONE', 'TWO', 'NEW', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN', 'GMT', 'UTC', 'ALL', 'OUT', 'OFF', 'NOW', 'GET', 'GOT', 'SAID', 'SAYS']);
        preg_match_all('/\b[A-Z]{3}\b/', $combined, $matches);
        $otherAirports = [];
        foreach (array_unique($matches[0] ?? []) as $token) {
            if ($token !== $code && ! isset($stopWords[$token]) && $airportNames->has($token)) {
                $otherAirports[$token] = $airportNames[$token];
            }
        }

        // Country mentions.
        $countryMentions = [];
        foreach (Country::pluck('name') as $name) {
            if ($name && stripos($combined, $name) !== false) {
                $countryMentions[] = $name;
            }
        }

        // Scope signals in the source text.
        $scopeSignals = [];
        foreach (['nationwide', 'country-wide', 'countrywide', 'across the country', 'airspace', 'all airports', 'multiple airports', 'several airports'] as $phrase) {
            if (stripos($combined, $phrase) !== false) {
                $scopeSignals[] = $phrase;
            }
        }

        // Relevant court decisions (keyword overlap with kept sources).
        $terms = array_values(array_filter(['strike', 'technical', 'delay', 'cancellation', 'court', 'judgment', 'judgement'], fn ($t) => stripos($combined, $t) !== false));
        $courtMatches = [];
        if ($terms !== []) {
            $courtMatches = CourtDecision::query()
                ->where(function ($q) use ($terms) {
                    foreach ($terms as $term) {
                        $q->orWhere('principle', 'like', "%{$term}%")
                            ->orWhere('summary', 'like', "%{$term}%")
                            ->orWhere('case_name', 'like', "%{$term}%");
                    }
                })
                ->orderByDesc('decision_date')
                ->limit(4)
                ->get()
                ->map(fn ($d) => [
                    'case_name' => $d->case_name,
                    'citation' => $d->citation,
                ])
                ->all();
        }

        if (! empty($localEvents)) {
            $recommendation = 'A matching EoC event is already recorded in the local database (see below). A human assessor should decide the claim outcome; the system only recommends.';
        } elseif ($results !== []) {
            $recommendation = 'Live reports were found but no matching local EoC record exists. Verify the event from the sources below, then record it in the database (or assess manually) before relying on it.';
        } else {
            $recommendation = 'No live reports were found through the free engines searched. Treat this as a coverage gap, not as proof that nothing happened.';
        }

        // Same-country airports cross-check: when an airport search finds other
        // airports, note how many airports in the same country were mentioned.
        $sameCountryAirports = [];
        if ($code !== '' && $otherAirports !== []) {
            $airport = Airport::where('iata_code', $code)->first();
            $countryId = $airport?->country_id;
            if ($countryId) {
                $countryAirports = Airport::where('country_id', $countryId)
                    ->whereIn('iata_code', array_keys($otherAirports))
                    ->pluck('name', 'iata_code');
                $sameCountryAirports = $countryAirports->all();
            }
        }

        // AI-driven structured analysis for EoC events using PerplexityDecider.
        $analysis = $this->decideAnalysis($combined, $code, $date, $countryName, $countryMode ?? false);

        return [
            'filteredOut' => $filteredOut,
            'earliestDate' => $dates[0] ?? null,
            'latestDate' => $dates[count($dates) - 1] ?? null,
            'otherAirports' => $otherAirports,
            'sameCountryAirports' => $sameCountryAirports,
            'countryMentions' => array_values(array_unique($countryMentions)),
            'scopeSignals' => $scopeSignals,
            'courtMatches' => $courtMatches,
            'recommendation' => $recommendation,
            'aiAnalysis' => $analysis,
        ];
    }

    /**
     * Use PerplexityDecider to derive structured information from the live
     * search results: disruption cause, airline attribution, and airport list.
     */
    private function decideAnalysis(string $combined, string $code, ?string $date, ?string $countryName, bool $countryMode): array
    {
        if (trim($combined) === '') {
            return [
                'status' => 'skipped',
                'error' => 'No source text to analyse.',
            ];
        }

        $questions = [];
        if ($code !== '' || $countryMode) {
            $questions['disruption_cause'] = [
                'type' => 'choice',
                'instructions' => 'Identify the primary cause of disruption for '.$this->targetName($code, $countryName, $countryMode).'. Choose one of the listed causes.',
                'criteria' => [
                    'strike' => 'Industrial action, walkout, labour dispute',
                    'weather' => 'Storm, snow, fog, hurricane, flood, thunderstorm, severe weather',
                    'technical' => 'Technical fault, equipment failure, bird strike',
                    'atc' => 'Air traffic control issue, restriction, system outage',
                    'security' => 'Security threat, drone, evacuation, bomb scare',
                    'political' => 'Political instability, protest, civil unrest',
                    'closure' => 'Airport closure, ground stop, regulatory restriction',
                    'unknown' => 'Cause not clear from the sources',
                ],
            ];
        }

        $questions['affected_airlines'] = [
            'type' => 'choice',
            'instructions' => 'List airlines explicitly mentioned as affected by the disruption in the sources.',
            'criteria' => [
                'multiple' => 'Two or more airlines are explicitly named as affected',
                'single' => 'One specific airline is named as affected',
                'none' => 'No airline is explicitly named as affected',
            ],
        ];

        $questions['affected_airports'] = [
            'type' => 'noul',
            'instructions' => 'Does the event affect multiple airports (country-wide or regional), or is it limited to a single airport?',
        ];

        $decision = $this->decider->decide($combined, $questions);

        if ($decision['error'] !== null) {
            return [
                'status' => 'error',
                'error' => $decision['error'],
            ];
        }

        $answers = $decision['answers'] ?? [];
        $cause = $answers['disruption_cause']['choice'] ?? null;
        $airlines = $answers['affected_airlines']['choice'] ?? null;
        $multipleAirports = $answers['affected_airports']['noul'] ?? null;

        return [
            'status' => 'ok',
            'model' => $decision['model'] ?? null,
            'cause' => $cause,
            'airlinesScope' => $airlines,
            'multipleAirports' => $multipleAirports,
            'rawAnswers' => $answers,
        ];
    }

    private function targetName(string $code, ?string $countryName, bool $countryMode): string
    {
        if ($countryMode) {
            return 'the '.$countryName.' region';
        }

        if ($code !== '') {
            $airport = Airport::where('iata_code', $code)->first();
            if ($airport) {
                return $airport->name.' ('.$code.')';
            }
        }

        return $code !== '' ? 'airport '.$code : 'this location';
    }
}
