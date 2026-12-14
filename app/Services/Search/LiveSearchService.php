<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Live, key-less web search for disruption evidence at an airport.
 *
 * Model (retrieve -> verify -> rank), mirroring how answer engines work:
 *  1. Retrieve candidates from free engines that work server-side from
 *     this network: Google News RSS (plain-word queries — quoted/OR
 *     syntax breaks its date operators) and the Wikipedia API (descriptive
 *     User-Agent required). Bing/GDELT/DuckDuckGo were removed after
 *     testing: they return bot-walls or generic junk from server-side
 *     PHP clients and contributed no kept results.
 *  2. Verify each candidate: source must be Official / Reputable / Local
 *     news, English, about the searched airport (or its country's
 *     airspace), with an event category present (strike, closure/ground
 *     stop, disruption, weather, ATC, security, technical).
 *  3. Rank by relevance score, source tier, and date proximity.
 *
 * Results are merged with the local EoC database and court decisions and
 * summarised by a transparent rule-based analysis. Engine failures are
 * reported, not hidden. Payloads contain plain arrays only (cache-safe).
 */
class LiveSearchService
{
    private const CACHE_MINUTES = 30;

    private const USER_AGENT = 'AviationEvidence/1.0 (https://github.com/KirozR/aviation-evidence; contact kirollosadelshaker@gmail.com)';

    /**
     * @return array<string, mixed>
     */
    public function search(string $airportCode, ?string $date = null, bool $refresh = false): array
    {
        $code = strtoupper(trim($airportCode));
        $cacheKey = 'live-search:v3:'.sha1($code.'|'.($date ?? 'all'));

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

        foreach ([
            'Google News' => fn () => $this->googleNews($corePhrase, $code, $date),
            'Wikipedia' => fn () => $this->wikipedia($corePhrase, $date),
        ] as $engine => $run) {
            try {
                $results = array_merge($results, $run());
            } catch (\Throwable $e) {
                $errors[$engine] = $e->getMessage();
            }
        }

        $results = $this->dedupe($results);
        $filtered = $this->filterAndScore($results, $code, $airportName, $airport?->city, $countryName, $date);
        $filteredOut = count($results) - count($filtered);
        $results = $filtered;

        $perEngine = ['Google News' => 0, 'Wikipedia' => 0];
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

    private function localEvents(string $code, ?string $date, ?Airport $airport): array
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

    private function googleNews(string $corePhrase, string $code, ?string $date): array
    {
        // Plain words only: Google News RSS ignores/misparses quoted
        // phrases and OR groups together with after:/before: operators.
        $suffix = $date
            ? ' after:'.$date.' before:'.Carbon::parse($date)->addDays(2)->toDateString()
            : '';

        $queries = [
            $corePhrase.' ground stop'.$suffix,
            $corePhrase.' strike'.$suffix,
            $code.' ground stop storm'.$suffix,
        ];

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

    private function wikipedia(string $corePhrase, ?string $date): array
    {
        $terms = $corePhrase.' (strike OR closure OR incident OR disruption OR storm)';
        if ($date) {
            $terms .= ' '.Carbon::parse($date)->year;
        }

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => self::USER_AGENT])
            ->get('https://en.wikipedia.org/w/api.php', [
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
    private function filterAndScore(array $results, string $code, string $airportName, ?string $city, ?string $countryName, ?string $date): array
    {
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of', 'main'];
        $cityTokens = $city ? array_map('strtolower', preg_split('/[^A-Za-z]+/', $city) ?: []) : [];
        $distinctive = array_values(array_filter(
            array_map('strtolower', preg_split('/[^A-Za-z]+/', $airportName) ?: []),
            fn ($t) => strlen($t) >= 4 && ! in_array($t, $generic, true) && ! in_array($t, $cityTokens, true)
        ));

        $tierBonus = [1 => 40, 2 => 25, 3 => 15];
        $kept = [];

        foreach ($results as $result) {
            $tier = $this->sourceTier($result['domain'] ?? '', $distinctive);
            if ($tier === null) {
                continue;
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

            $mention = $this->airportMention($text, $code, $distinctive, $cityTokens, $countryName);
            // Generic airport-event coverage (e.g. a regional ground-stop
            // headline that does not name this airport in the snippet)
            // counts, but less than an explicit airport mention.
            $genericScore = preg_match('/\b(airports?|flights?|airspace|air traffic|ground stop|faa)\b/i', $text) ? 30 : 0;
            $mentionScore = max($mention['score'], $genericScore);
            if ($mentionScore === 0) {
                continue;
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
        if ($d === '') {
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
            'en.wikipedia.org', 'aljazeera.com', 'theweek.com',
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
    private function analyse(array $results, $localEvents, string $code, ?string $date, int $filteredOut = 0): array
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
