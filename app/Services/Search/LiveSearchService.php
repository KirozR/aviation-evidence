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

        $localEvents = $this->localEvents($code, $date, $airport);

        $results = [];
        $errors = [];
        $perEngine = [];

        foreach ([
            'Google News' => fn () => $this->googleNews($airportName, $code, $date),
            'Bing' => fn () => $this->bing($airportName, $code, $date),
            'Wikipedia' => fn () => $this->wikipedia($airportName, $code, $date),
            'GDELT' => fn () => $this->gdelt($airportName, $date),
            'DuckDuckGo' => fn () => $this->duckDuckGo($airportName, $date),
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
        usort($results, function ($a, $b) {
            if ($a['date'] && $b['date']) {
                return strcmp($b['date'], $a['date']);
            }

            return $a['date'] ? -1 : 1;
        });

        $payload = [
            'airportCode' => $code,
            'airportName' => $airportName,
            'countryName' => $countryName,
            'date' => $date,
            'results' => $results,
            'totalFound' => count($results),
            'perEngine' => $perEngine,
            'engineErrors' => $errors,
            'localEvents' => $localEvents,
            'analysis' => $this->analyse($results, $localEvents, $code, $date),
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

    private function googleNews(string $airportName, string $code, ?string $date): array
    {
        $query = '"'.$airportName.'" ('.$this->keywords().')';
        if ($date) {
            $query .= ' after:'.$date.' before:'.Carbon::parse($date)->addDay()->toDateString();
        }

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (AviationEvidence/1.0)'])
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
            $results[] = [
                'title' => trim((string) $item->title),
                'url' => trim((string) $item->link),
                'source' => isset($item->source) ? trim((string) $item->source) : 'Google News',
                'snippet' => trim(strip_tags((string) ($item->description ?? ''))),
                'date' => isset($item->pubDate) ? Carbon::parse((string) $item->pubDate)->toDateString() : null,
                'engine' => 'Google News',
            ];
        }

        return $results;
    }

    private function bing(string $airportName, string $code, ?string $date): array
    {
        $query = '"'.$airportName.'" ('.$this->keywords().')'.($date ? ' '.$date : '');

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])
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
            $results[] = [
                'title' => trim($link->textContent),
                'url' => $link->getAttribute('href'),
                'source' => parse_url($link->getAttribute('href'), PHP_URL_HOST) ?: 'Bing',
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
        $terms = '"'.$airportName.'" airport (strike OR closure OR incident OR disruption)';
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
            'snippet' => trim(strip_tags(html_entity_decode($hit['snippet'] ?? ''))),
            'date' => null,
            'engine' => 'Wikipedia',
        ], $hits);
    }

    private function gdelt(string $airportName, ?string $date): array
    {
        $params = [
            'query' => '"'.$airportName.'" airport ('.$this->keywords().')',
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
            'snippet' => '',
            'date' => isset($a['seendate']) ? Carbon::createFromFormat('YmdHis', $a['seendate'])?->toDateString() : null,
            'engine' => 'GDELT',
        ], $articles);
    }

    private function duckDuckGo(string $airportName, ?string $date): array
    {
        $query = '"'.$airportName.'" ('.$this->keywords().')'.($date ? ' '.$date : '');

        $response = Http::timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])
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
     * Deterministic analysis of the found sources: dates, affected
     * airports/countries, scope signals, matching court decisions and a
     * suggested next step. Wording is evidence-bound ("sources mention...")
     * rather than asserting facts the snippets do not support.
     */
    private function analyse(array $results, $localEvents, string $code, ?string $date): array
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
