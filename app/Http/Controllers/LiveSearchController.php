<?php

namespace App\Http\Controllers;

use App\Models\Airport;
use App\Models\EocEvent;
use App\Services\Search\LiveSearchService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class LiveSearchController extends Controller
{
    public function index(Request $request, LiveSearchService $liveSearch)
    {
        $airportRaw = trim((string) $request->query('airport', ''));
        $dateRaw = trim((string) $request->query('date', ''));
        $formError = null;
        $date = null;
        $result = null;

        if ($airportRaw !== '' && ! preg_match('/^[A-Za-z]{3}$/', $airportRaw)) {
            $formError = 'Enter a 3-letter airport code (e.g. LHR).';
        }

        if ($dateRaw !== '') {
            $date = $this->parseDate($dateRaw);
            if ($date === null) {
                $formError = trim($formError.' Enter the date as DD/MM/YYYY or DD-MM-YYYY (e.g. 14/05/2026).');
            }
        }

        if ($formError === null && $airportRaw !== '') {
            $result = $liveSearch->search(
                strtoupper($airportRaw),
                $date,
                $request->boolean('refresh')
            );
        }

        return view('pages.search.live', [
            'result' => $result,
            'airportInput' => $airportRaw,
            'dateDisplay' => $date ? Carbon::parse($date)->format('d/m/Y') : $dateRaw,
            'formError' => $formError,
        ]);
    }

    /**
     * Human-confirmed save of a live result into the EoC database.
     */
    public function saveEoc(Request $request)
    {
        $validated = $request->validate([
            'airport_code' => 'required|string|size:3|alpha',
            'title' => 'required|string|max:500',
            'url' => 'required|url|max:1000',
            'source' => 'nullable|string|max:255',
            'tier_label' => 'nullable|in:Official,Reputable,Local news',
            'date' => 'nullable|date',
            'snippet' => 'nullable|string|max:1000',
        ]);

        $code = strtoupper($validated['airport_code']);

        if (EocEvent::where('source_url', $validated['url'])->exists()) {
            return redirect()->route('search.live', ['airport' => $code, 'date' => $validated['date'] ?? null])
                ->with('success', 'This source is already in the EoC database.');
        }

        $airport = Airport::where('iata_code', $code)->first();
        $text = $validated['title'].' '.($validated['snippet'] ?? '');
        $grade = match ($validated['tier_label'] ?? '') {
            'Official' => 'official_record',
            'Reputable', 'Local news' => 'reputable_reporting',
            default => 'unverified_lead',
        };

        $event = EocEvent::create([
            'event_type' => $this->inferEventType($text),
            'description' => trim($validated['title'].(! empty($validated['snippet']) ? ' — '.$validated['snippet'] : '')),
            'start_date' => $validated['date'] ?? now()->toDateString(),
            'end_date' => $validated['date'] ?? null,
            'airport_id' => $airport?->id,
            'country_id' => $airport?->country_id,
            'scope' => $airport ? 'airport' : 'global',
            'source_url' => $validated['url'],
            'source_name' => $validated['source'] ?? null,
            'grade' => $grade,
            'is_verified' => true,
        ]);

        \App\Models\AuditLog::record('create_eoc_from_live_search', 'EocEvent', $event->id, ['source_url' => $validated['url']]);

        // Learn: a human confirmed this publisher, so trust it in future
        // live searches at the tier the user saw.
        $host = parse_url($validated['url'], PHP_URL_HOST) ?: '';
        if ($host !== '' && ! empty($validated['tier_label'])) {
            \App\Models\TrustedDomain::register($host, $validated['tier_label'], 'Confirmed in Live Event Search');
        }

        $dateParam = ! empty($validated['date']) ? Carbon::parse($validated['date'])->format('d/m/Y') : null;

        return redirect()->route('search.live', ['airport' => $code, 'date' => $dateParam])
            ->with('success', 'Event added to the EoC database.');
    }

    private function inferEventType(string $text): string
    {
        return match (true) {
            (bool) preg_match('/\bstrik\w*|walkout/i', $text) => 'airline_strike',
            (bool) preg_match('/\b(ground stop|closure|closed|halted)\b/i', $text) => 'airport_closure',
            (bool) preg_match('/\b(air traffic|atc)\b/i', $text) => 'atc_strike',
            (bool) preg_match('/\b(storm\w*|weather|snow|fog|flood\w*|hurricane)\b/i', $text) => 'weather',
            (bool) preg_match('/\b(drone)\b/i', $text) => 'drone_incident',
            default => 'disruption',
        };
    }

    /**
     * Accepts European DD/MM/YYYY (and ISO YYYY-MM-DD for shared links).
     * Returns a Y-m-d string, or null when the value is not a real date.
     */
    private function parseDate(string $value): ?string
    {
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3])
                ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1])
                : null;
        }

        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                ? sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3])
                : null;
        }

        return null;
    }
}
