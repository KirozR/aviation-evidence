<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\EocEvent;
use App\Models\Airport;
use App\Models\Airline;
use App\Models\CourtDecision;
use App\Models\Country;
use App\Services\Search\ImpactSummaryService;
use Illuminate\Support\Facades\Http;

class SearchController extends Controller
{
    public function airport(Request $request)
    {
        $code = $request->query('code');
        $results = [];
        $summary = null;

        if ($code) {
            $airport = Airport::where('iata_code', $code)->first();
            if ($airport) {
                $events = EocEvent::where('airport_id', $airport->id)->get();
                foreach ($events as $e) {
                    $results[] = [
                        'airport' => $airport->iata_code,
                        'country' => $airport->country->name,
                        'source_url' => $e->source_url,
                        'grade' => $e->grade
                    ];
                }
                $summary = (new ImpactSummaryService())->build($results, $airport->name, $airport->country->name);
            }
        }

        return view('pages.search.airport', compact('results', 'summary', 'code'));
    }

    public function airline(Request $request)
    {
        $code = $request->query('code');
        $month = $request->query('month');
        $year = $request->query('year');
        $liveSearch = $request->query('live_search') === '1';

        $airline = null;
        $localResults = [];
        $liveResults = [];
        $courtReferences = [];

        if ($code) {
            $airline = Airline::where('iata_code', $code)->first();

            // Local database results (EoC events for this airline)
            if ($airline) {
                $query = EocEvent::where('airline_id', $airline->id);

                if ($month) {
                    $query->whereMonth('start_date', $month);
                }
                if ($year) {
                    $query->whereYear('start_date', $year);
                }

                $localResults = $query->orderByDesc('start_date')->get();
            }

            // Live AI search when enabled
            if ($liveSearch && $code && $month && $year) {
                $liveResults = $this->searchAirlineStrikes($airline->name ?? $code, (int) $code, (int) $month, (int) $year);
            }

            // Find related court decisions for reference
            $courtReferences = CourtDecision::where(function ($q) use ($code) {
                $q->where('principle', 'like', "%{$code}%")
                    ->orWhere('summary', 'like', "%{$code}%")
                    ->orWhere('case_name', 'like', "%{$code}%");
            })->where(function ($q) {
                $q->where('principle', 'like', '%strike%')
                    ->orWhere('summary', 'like', '%strike%')
                    ->orWhere('case_name', 'like', '%strike%');
            })->orderByDesc('decision_date')->limit(5)->get();
        }

        return view('pages.search.airline', compact(
            'code', 'month', 'year', 'airline',
            'localResults', 'liveResults', 'courtReferences'
        ));
    }

    /**
     * Search for airline/labor strike events via live search engines.
     */
    private function searchAirlineStrikes(string $airlineName, string $airlineCode, int $month, int $year): array
    {
        $results = [];
        $yearStr = (string) $year;

        $queries = [
            "{$airlineName} strike {$airlineCode} {$month}/{$yearStr}",
            "{$airlineName} strike {$airlineCode} {$yearStr}",
            "{$airlineCode} airline walkout {$yearStr}",
            "{$airlineName} labor dispute {$airlineCode} {$yearStr}",
            "{$airlineName} industrial action {$airlineCode} {}",
        ];

        foreach ($queries as $query) {
            $query = str_replace('{}', $month . '/' . $yearStr, $query);
            $googleResults = $this->googleNewsWithSite($query);
            $results = array_merge($results, $googleResults);

            if (count($results) >= 10) {
                break;
            }
        }

        $results = $this->dedupeResults($results);

        $strikeResults = [];
        foreach ($results as $r) {
            $text = strtolower(($r['title'] ?? '') . ' ' . ($r['snippet'] ?? ''));
            if (preg_match('/\b(strike|walkout|industrial action|labor dispute|labour dispute|flight cancellation|cancelled|grounded)\b/', $text)) {
                $strikeResults[] = $r;
            }
        }

        return array_slice($strikeResults, 0, 10);
    }

    /**
     * Google News RSS search with site query support.
     */
    private function googleNewsWithSite(string $query, string $airlineName = ''): array
    {
        $response = Http::timeout(15)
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

        if (! $response->successful()) {
            return [];
        }

        return $this->parseGoogleRss($response->body(), $airlineName);
    }

    private function parseGoogleRss(string $body, string $airlineName = ''): array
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
                'date' => isset($item->pubDate) ? \Carbon\Carbon::parse((string) $item->pubDate)->toDateString() : null,
                'airline' => $airlineName,
            ];
        }

        return $results;
    }

    private function dedupeResults(array $results): array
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
     * Save an airline strike event from live search results.
     * Differentiates between airline strikes (passenger eligible) and AOC events.
     */
    public function storeAirlineStrike(Request $request)
    {
        $validated = $request->validate([
            'event_type' => 'required|in:airline_strike,aoc_weather,aoc_atc_strike,aoc_security,aoc_technical,aoc_political',
            'description' => 'required|string|max:1000',
            'airline_id' => 'nullable|exists:airlines,id',
            'airport_id' => 'nullable|exists:airports,id',
            'country_id' => 'nullable|exists:countries,id',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'source_url' => 'nullable|url|max:1000',
            'source_name' => 'nullable|string|max:255',
            'scope' => 'nullable|in:single,multi,global',
            'is_verified' => 'boolean',
        ]);

        // Check for duplicates by source_url
        if ($validated['source_url'] && EocEvent::where('source_url', $validated['source_url'])->exists()) {
            return redirect()->route('search.airline', array_filter([
                'code' => $request->input('airline_code'),
                'month' => $request->input('month'),
                'year' => $request->input('year'),
            ]))->with('error', 'This strike event source URL is already in the database.');
        }

        $event = EocEvent::create([
            'event_type' => $validated['event_type'],
            'description' => $validated['description'],
            'airline_id' => $validated['airline_id'] ?? null,
            'airport_id' => $validated['airport_id'] ?? null,
            'country_id' => $validated['country_id'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'source_url' => $validated['source_url'] ?? null,
            'source_name' => $validated['source_name'] ?? null,
            'scope' => $validated['scope'] ?? 'single',
            'is_verified' => $validated['is_verified'] ?? false,
        ]);

        \App\Models\AuditLog::record('create_airline_strike_from_search', 'EocEvent', $event->id, [
            'event_type' => $validated['event_type'],
            'airline_id' => $validated['airline_id'] ?? null,
            'is_verified' => $validated['is_verified'] ?? false,
        ]);

        return redirect()->route('search.airline', array_filter([
            'code' => $request->input('airline_code'),
            'month' => $request->input('month'),
            'year' => $request->input('year'),
        ]))->with('success', 'Strike event saved to the database.');
    }
}
