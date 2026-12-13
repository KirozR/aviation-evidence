<?php

namespace App\Services\Search;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Models\EocEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Live, key-less web search for disruption evidence at an airport.
 *
 * Engines (all free public endpoints, best-effort):
 *  - Google News RSS search feed (news)
 *  - Bing HTML search results (web)
 *  - Wikipedia API (encyclopaedic incident articles)
 *  - GDELT DOC news API (often rate-limited per IP; handled gracefully)
 *  - DuckDuckGo HTML (frequently bot-checked; handled gracefully)
 *
 * Results are merged with the local EoC database and court decisions, and
 * summarised by a transparent rule-based analysis (no external AI service).
 * Every engine failure is reported rather than hidden.
 */
class LiveSearchService
{
    private const CACHE_MINUTES = 30;

    /**
     * @return array<string, mixed>
     */
    public function search(string $airportCode, ?string $date = null, bool $refresh = false): array
    {
        $code = strtoupper(trim($airportCode));
        $cacheKey = 'live-search:'.sha1($code.'|'.($date ?? 'all'));

        if (! $refresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $airport = Airport::where('iata_code', $code)->with('country')->first();
        $airportName = $airport?->name ?? $code;
        $countryName = $airport?->country?->name;
        $corePhrase = $this->corePhrase($airportName, $code);

        $localEvents = $this->localEvents($code, $date, $airport);

        $results = [];
        $errors = [];
        $perEngine = [];

        foreach ([
            'Google News' => fn () => $this->googleNews($corePhrase, $code, $date),
            'Bing' => fn () => $this->bing($corePhrase, $code, $date),
            'Wikipedia' => fn () => $this->wikipedia($corePhrase, $code, $date),
            'GDELT' => fn () => $this->gdelt($corePhrase, $date),
            'DuckDuckGo' => fn () => $this->duckDuckGo($corePhrase, $date),
        ] as $engine => $run) {
            try {
                $found = $run();
                $perEngine[$engine] = count($found);
                $results = array_merge($results, $found);
            } catch (\Throwable $e) {
                $perEngine[$engine] = 0;
                $errors[$engine] = $e->getMessage();
            }
        }

        $results = $this->dedupe($results);
        $filtered = $this->filterResults($results, $code, $airportName, $airport?->city, $countryName, $date);
        $filteredOut = count($results) - count($filtered);
        $results = $filtered;

        $perEngine = array_fill_keys(array_keys($perEngine), 0);
        foreach ($results as $result) {
            $perEngine[$result['engine']] = ($perEngine[$result['engine']] ?? 0) + 1;
        }

        $payload = [
            'airportCode' => $code,
            'airportName' => $airportName,
            'countryName' => $countryName,
            'date' => $date,
            'results' => $results,
            'totalFound' => count($results),
            'perEngine' => $perEngine,
            'engineErrors' => $errors,
            'filteredOutCount' => $filteredOut,
            'localEvents' => $localEvents,
            'analysis' => $this->analyse($results, $localEvents, $code, $date, $filteredOut),
            'searchedAt' => now()->toDateTimeString(),
        ];

        Cache::put($cacheKey, $payload, now()->addMinutes(self::CACHE_MINUTES));

        return $payload;
    }

    private function localEvents(string $code, ?string $date, ?Airport $airport)
    {
        $query = EocEvent::with(['airport', 'airline', 'country'])
            ->where(function ($q) use ($airport, $code) {
                if ($airport) {
                    $q->orWhere('airport_id', $airport->id);
                    if ($airport->country_id) {
                        $q->orWhere('country_id', $airport->country_id);
                    }
                }
                $q->orWhere('scope', 'global')
                    ->orWhere('affected_airports', 'like', '%"'.$code.'"%');
            })
            ->orderByDesc('start_date');

        if ($date) {
            $query->whereRaw('DATE(start_date) <= ?', [$date])
                ->where(function ($q) use ($date) {
                    $q->whereNull('end_date')->orWhereRaw('DATE(end_date) >= ?', [$date]);
                });
        }

        // Plain arrays only: cached payloads must survive serialization
        // across requests (Eloquent collections do not reliably).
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

    private function keywords(): string
    {
        return 'strike OR closure OR disruption OR cancelled OR "extraordinary circumstances"';
    }

    /**
     * Short phrase news articles actually use for this airport, e.g.
     * "London Heathrow Airport", "Frankfurt Airport", "Charles Gaulle Airport".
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

        $phrase = implode(' ', array_slice($tokens, 0, 2));

        return $phrase.' Airport';
    }

    private function googleNews(string $airportName, string $code, ?string $date): array
    {
        $query = $airportName.' '.$this->keywords();
        if ($date) {
            $query .= ' after:'.$date.' before:'.Carbon::parse($date)->addDay()->toDateString();
        }

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (AviationEvidence/1.0)', 'Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('https://news.google.com/rss/search', [
                'q' => $query,
                'hl' => 'en-GB',
                'gl' => 'GB',
                'ceid' => 'GB:en',
            ]);

        $response->throw();
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body());
        libxml_use_internal_errors($previous);

        if ($xml === false || ! isset($xml->channel->item)) {
            throw new \RuntimeException('Unexpected Google News response');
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

    private function bing(string $airportName, string $code, ?string $date): array
    {
        $query = $airportName.' ('.$this->keywords().')'.($date ? ' '.$date : '');

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('https://www.bing.com/search', ['q' => $query]);

        $response->throw();
        $document = $this->dom($response->body());
        if (! $document) {
            throw new \RuntimeException('Could not parse Bing results');
        }

        $xpath = new \DOMXPath($document);
        $results = [];
        foreach ($xpath->query("//li[contains(concat(' ', normalize-space(@class), ' '), ' b_algo ')]") as $node) {
            $link = $xpath->query('.//h2/a', $node)->item(0);
            if (! $link instanceof \DOMElement) {
                continue;
            }
            $snippetNode = $xpath->query('.//p', $node)->item(0);
            $href = $link->getAttribute('href');
            // Bing wraps results in /ck/a redirects: decode the real URL.
            parse_str((string) parse_url($href, PHP_URL_QUERY), $qs);
            if (! empty($qs['u']) && str_starts_with($qs['u'], 'a1')) {
                $decoded = base64_decode(substr($qs['u'], 2), true);
                if ($decoded !== false && str_starts_with($decoded, 'http')) {
                    $href = $decoded;
                }
            }
            $results[] = [
                'title' => trim($link->textContent),
                'url' => $href,
                'source' => parse_url($href, PHP_URL_HOST) ?: 'Bing',
                'domain' => parse_url($href, PHP_URL_HOST) ?: '',
                'snippet' => $snippetNode ? trim($snippetNode->textContent) : '',
                'date' => null,
                'engine' => 'Bing',
            ];
        }

        if ($results === []) {
            throw new \RuntimeException('No Bing results parsed (blocked or empty)');
        }

        return $results;
    }

    private function wikipedia(string $airportName, string $code, ?string $date): array
    {
        $terms = $airportName.' (strike OR closure OR incident OR disruption)';
        if ($date) {
            $terms .= ' '.Carbon::parse($date)->year;
        }

        $response = Http::timeout(15)->get('https://en.wikipedia.org/w/api.php', [
            'action' => 'query',
            'list' => 'search',
            'srsearch' => $terms,
            'format' => 'json',
            'srlimit' => 10,
        ]);

        $response->throw();
        $hits = $response->json('query.search', []);

        return array_map(fn ($hit) => [
            'title' => $hit['title'] ?? '',
            'url' => 'https://en.wikipedia.org/wiki/'.urlencode(str_replace(' ', '_', $hit['title'] ?? '')),
            'source' => 'Wikipedia',
            'domain' => 'en.wikipedia.org',
            'snippet' => trim(strip_tags(html_entity_decode($hit['snippet'] ?? ''))),
            'date' => null,
            'engine' => 'Wikipedia',
        ], $hits);
    }

    private function gdelt(string $airportName, ?string $date): array
    {
        $params = [
            'query' => $airportName.' ('.$this->keywords().') sourcelang:english',
            'mode' => 'ArtList',
            'format' => 'json',
            'maxrecords' => 15,
            'sort' => 'datedesc',
        ];

        if ($date) {
            $params['startdatetime'] = Carbon::parse($date)->format('YmdHis');
            $params['enddatetime'] = Carbon::parse($date)->addDays(2)->format('YmdHis');
        } else {
            $params['timespan'] = '6months';
        }

        $response = Http::timeout(15)->get('https://api.gdeltproject.org/api/v2/doc/doc', $params);

        try {
            $articles = $response->json('articles');
        } catch (\Throwable) {
            $articles = null;
        }

        if (! is_array($articles)) {
            // GDELT returns a plain-text rate-limit notice instead of JSON.
            throw new \RuntimeException('GDELT rate-limited or unexpected response (limit: 1 request / 5s per IP)');
        }

        return array_map(fn ($a) => [
            'title' => $a['title'] ?? '',
            'url' => $a['url'] ?? '',
            'source' => $a['domain'] ?? 'GDELT',
            'domain' => $a['domain'] ?? '',
            'snippet' => '',
            'date' => isset($a['seendate']) ? Carbon::createFromFormat('YmdHis', $a['seendate'])?->toDateString() : null,
            'engine' => 'GDELT',
        ], $articles);
    }

    private function duckDuckGo(string $airportName, ?string $date): array
    {
        $query = $airportName.' ('.$this->keywords().')'.($date ? ' '.$date : '');

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
            ->get('https://html.duckduckgo.com/html/', ['q' => $query]);

        $response->throw();
        if (! str_contains($response->body(), 'result__a')) {
            throw new \RuntimeException('DuckDuckGo returned no results (bot check) for this IP');
        }

        $document = $this->dom($response->body());
        $xpath = new \DOMXPath($document);
        $links = $xpath->query("//a[contains(@class, 'result__a')]");
        $snippets = $xpath->query("//a[contains(@class, 'result__snippet')]");

        $results = [];
        foreach ($links as $i => $link) {
            $href = $link->getAttribute('href');
            parse_str((string) parse_url($href, PHP_URL_QUERY), $qs);
            $results[] = [
                'title' => trim($link->textContent),
                'url' => $qs['uddg'] ?? $href,
                'source' => parse_url($qs['uddg'] ?? $href, PHP_URL_HOST) ?: 'DuckDuckGo',
                'domain' => parse_url($qs['uddg'] ?? $href, PHP_URL_HOST) ?: '',
                'snippet' => isset($snippets[$i]) ? trim($snippets[$i]->textContent) : '',
                'date' => null,
                'engine' => 'DuckDuckGo',
            ];
        }

        return $results;
    }

    private function dom(string $html): ?\DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadHTML($html);
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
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
     * Keep only official/reliable sources that are actually about this
     * airport (or its country's airspace), in English, and — when a date
     * was searched — within a week of it. Official sources sort first.
     */
    private function filterResults(array $results, string $code, string $airportName, ?string $city, ?string $countryName, ?string $date): array
    {
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of'];
        $cityTokens = $city ? array_map('strtolower', preg_split('/\s+/', trim($city)) ?: []) : [];
        $distinctive = array_values(array_filter(
            array_map('strtolower', preg_split('/[^A-Za-z]+/', $airportName) ?: []),
            fn ($t) => strlen($t) >= 4 && ! in_array($t, $generic, true) && ! in_array($t, $cityTokens, true)
        ));

        $filtered = [];
        foreach ($results as $result) {
            $tier = $this->sourceTier($result['domain'] ?? '');
            if ($tier === null) {
                continue;
            }

            $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
            if (! $this->isRelevant($text, $code, $distinctive, $cityTokens, $countryName)) {
                continue;
            }
            if ($this->isNonEnglishScript($text)) {
                continue;
            }
            if ($date && ! empty($result['date'])) {
                $days = (int) abs(Carbon::parse($result['date'])->diffInDays(Carbon::parse($date)));
                if ($days > 7) {
                    continue;
                }
            }

            $result['tier'] = $tier[0];
            $result['tierLabel'] = $tier[1];
            $filtered[] = $result;
        }

        usort($filtered, function ($a, $b) {
            if ($a['tier'] !== $b['tier']) {
                return $a['tier'] <=> $b['tier'];
            }
            if ($a['date'] && $b['date']) {
                return strcmp($b['date'], $a['date']);
            }

            return $a['date'] ? -1 : 1;
        });

        return $filtered;
    }

    /**
     * @return array{0: int, 1: string}|null [tier, label] or null when the
     *                                        source is not official/reliable
     */
    private function sourceTier(string $domain): ?array
    {
        $d = strtolower(preg_replace('/^www\./', '', trim($domain)) ?? '');
        if ($d === '') {
            return null;
        }

        $officialExact = [
            'civilaviationauthority.co.uk', 'caa.co.uk', 'eurocontrol.int',
            'easa.europa.eu', 'eur-lex.europa.eu', 'ec.europa.eu',
            'transport.ec.europa.eu', 'judiciary.uk', 'supremecourt.uk',
            'heathrow.com', 'fraport.com', 'aena.es', 'paris-aeroport.fr',
            'parisaeroports.fr', 'adp.fr', 'schiphol.nl',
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
        if (str_ends_with($d, '.gov.uk') || $d === 'gov.uk' || str_ends_with($d, '.europa.eu')
            || in_array($d, $officialExact, true)
            || str_contains($d, 'airport')
            || str_contains($d, 'heathrow')
            || str_contains($d, 'lufthansa')
            || in_array($d, $airlineOfficial, true)) {
            return [1, 'Official'];
        }

        $reputable = [
            'reuters.com', 'apnews.com', 'bbc.com', 'bbc.co.uk', 'dw.com',
            'theguardian.com', 'france24.com', 'euronews.com',
            'independent.co.uk', 'ft.com', 'bloomberg.com', 'skynews.com',
            'itv.com', 'lemonde.fr', 'elpais.com', 'faz.net', 'ansa.it',
            'politico.eu', 'flightglobal.com', 'aerotime.aero',
            'en.wikipedia.org',
            'aljazeera.com', 'theweek.com', 'standard.co.uk',
            'irishtimes.com', 'rte.ie', 'welt.de', 'zeit.de',
            'sueddeutsche.de', 'handelsblatt.com', 'spiegel.de',
            'tagesschau.de', 'franceinfo.fr', 'francetvinfo.fr',
            'lefigaro.fr', 'liberation.fr', 'elmundo.es', 'abc.es',
            'repubblica.it', 'corriere.it', 'nos.nl', 'volkskrant.nl',
            'svt.se', 'dn.se', 'yle.fi', 'dr.dk', 'nrk.no',
            'aftenposten.no', 'hs.fi', 'ekathimerini.com',
            'luxtimes.lu', 'rtl.lu', 'today.rtl.lu',
        ];
        if (in_array($d, $reputable, true)) {
            return [2, 'Reputable'];
        }

        return null;
    }

    private function isRelevant(string $text, string $code, array $distinctive, array $cityTokens, ?string $countryName): bool
    {
        if (! preg_match('/\b(strike\w*|closure\w*|closed|disrupt\w*|cancel\w*|delay\w*|airspace|drone|storm|flood\w*|walkout\w*|industrial action)\b/i', $text)) {
            return false;
        }

        if (preg_match('/\b'.preg_quote($code, '/').'\b/', $text)) {
            return true;
        }

        foreach ($distinctive as $token) {
            if (stripos($text, $token) !== false) {
                return true;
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
            return true;
        }

        return $countryName !== null
            && $countryName !== ''
            && stripos($text, $countryName) !== false
            && (bool) preg_match('/\b(airspace|air traffic|atc|nationwide|country-wide|strike\w*|closure\w*|disrupt\w*|cancel\w*)\b/i', $text);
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
     * Deterministic analysis of the found sources: dates, affected
     * airports/countries, scope signals, matching court decisions and a
     * suggested next step. Wording is evidence-bound ("sources mention...")
     * rather than asserting facts the snippets do not support.
     */
    private function analyse(array $results, $localEvents, string $code, ?string $date, int $filteredOut = 0): array
    {
        $combined = implode(' ', array_map(fn ($r) => ($r['title'] ?? '').' '.($r['snippet'] ?? ''), $results));

        $dated = array_values(array_filter($results, fn ($r) => ! empty($r['date'])));
        $dates = array_column($dated, 'date');
        sort($dates);

        // Other airports mentioned in the found sources. Only tokens that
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

        // Relevant court decisions (keyword overlap with found sources).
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

        return [
            'filteredOut' => $filteredOut,
            'earliestDate' => $dates[0] ?? null,
            'latestDate' => $dates[count($dates) - 1] ?? null,
            'otherAirports' => $otherAirports,
            'countryMentions' => array_values(array_unique($countryMentions)),
            'scopeSignals' => $scopeSignals,
            'courtMatches' => $courtMatches,
            'recommendation' => $recommendation,
        ];
    }
}
