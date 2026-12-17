<?php

namespace App\Http\Controllers;

use App\Models\Airport;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use App\Services\Search\LiveSearchService;
use App\Services\Search\SearchIntentParser;
use App\Services\Search\SourceTierEvaluator;
use Carbon\Carbon;
use Illuminate\Http\Request;

class LiveSearchController extends Controller
{
    public function index(Request $request, LiveSearchService $liveSearch, SearchIntentParser $intentParser)
    {
        $question = trim((string) $request->query('q', ''));
        $questionIntent = null;
        $questionResult = null;
        $airportRaw = trim((string) $request->query('airport', ''));
        $countryRaw = strtoupper(trim((string) $request->query('country', '')));
        $dateRaw = trim((string) $request->query('date', ''));
        $formError = null;
        $date = null;
        $result = null;

        if ($question !== '') {
            $confirmations = [];
            $confirmFrom = trim((string) $request->query('confirm_date_from', ''));
            $confirmTo = trim((string) $request->query('confirm_date_to', ''));
            if ($confirmFrom !== '' && $confirmTo !== '') {
                $confirmations['date_from'] = $confirmFrom;
                $confirmations['date_to'] = $confirmTo;
            }
            $confirmAirport = strtoupper(trim((string) $request->query('confirm_airport', '')));
            if ($confirmAirport !== '') {
                $confirmations['airport'] = $confirmAirport;
            }
            $confirmCountry = strtoupper(trim((string) $request->query('confirm_country', '')));
            if ($confirmCountry !== '') {
                $confirmations['country'] = $confirmCountry;
            }

            $questionIntent = $intentParser->parse($question, $confirmations);
            if ($questionIntent->canSearch()) {
                set_time_limit(300);
                $questionResult = $liveSearch->searchQuestion($questionIntent, $request->boolean('refresh'));
            } else {
                $questionResult = $liveSearch->clarificationPayload($questionIntent);
            }
            $result = $questionResult;
        } else {
            if ($airportRaw !== '' && ! preg_match('/^[A-Za-z]{3}$/', $airportRaw)) {
                $formError = 'Enter a 3-letter airport code (e.g. LHR).';
            }

            if ($countryRaw !== '' && ! preg_match('/^[A-Z]{2}$/', $countryRaw)) {
                $formError = trim("{$formError} Choose a country from the list.");
            } elseif ($countryRaw !== '' && ! Country::where('code', $countryRaw)->exists()) {
                $formError = trim("{$formError} Unknown country — choose one from the list.");
            }

            // Search by airport, or country-wide when only a country is chosen.
            // No error on the untouched form (initial page visit).
            if ($airportRaw === '' && $countryRaw === '' && $request->hasAny(['airport', 'country', 'date'])) {
                $formError = trim("{$formError} Enter an airport code or choose a country.");
            }

            if ($dateRaw !== '') {
                $date = $this->parseDate($dateRaw);
                if ($date === null) {
                    $formError = trim("{$formError} Enter the date as DD/MM/YYYY or DD-MM-YYYY (e.g. 14/05/2026).");
                }
            }

            if ($formError === null && ($airportRaw !== '' || $countryRaw !== '')) {
                // A live search fans out to several engines plus the AI
                // analysis call and routinely exceeds PHP's default 30s
                // execution limit; hitting it mid-request is a fatal error
                // that also prevents the result from being cached.
                set_time_limit(300);

                $result = $liveSearch->search(
                    strtoupper($airportRaw),
                    $date,
                    $request->boolean('refresh'),
                    $countryRaw !== '' ? $countryRaw : null
                );
            }
        }

        return view('pages.search.live', [
            'result' => $result,
            'airportInput' => $airportRaw,
            'countryInput' => $countryRaw,
            'countries' => Country::orderBy('name')->get(['code', 'name']),
            'dateDisplay' => $date ? Carbon::parse($date)->format('d/m/Y') : $dateRaw,
            'formError' => $formError,
            'question' => $question,
            'questionIntent' => $questionIntent,
        ]);
    }

    /**
     * Human-confirmed save of a live result into the EoC database.
     */
    public function saveEoc(Request $request)
    {
        $validated = $request->validate([
            'airport_code' => 'nullable|string|size:3|alpha',
            'country_code' => 'nullable|string|size:2|alpha',
            'title' => 'required|string|max:500',
            'url' => 'required|url|max:1000',
            'source' => 'nullable|string|max:255',
            'tier_label' => 'nullable|in:Official,Reputable,Local news,Unverified',
            'domain' => 'nullable|string|max:255',
            'date' => 'nullable|date',
            'search_date' => 'nullable|date',
            'snippet' => 'nullable|string|max:1000',
        ]);

        $code = strtoupper((string) ($validated['airport_code'] ?? ''));
        $countryCode = strtoupper((string) ($validated['country_code'] ?? ''));
        $backToSearch = array_filter(['airport' => $code !== '' ? $code : null, 'country' => $countryCode !== '' ? $countryCode : null, 'date' => $validated['date'] ?? null]);

        if (EocEvent::where('source_url', $validated['url'])->exists()) {
            return redirect()->route('search.live', $backToSearch)
                ->with('success', 'This source is already in the EoC database.');
        }

        $airport = $code !== '' ? Airport::where('iata_code', $code)->first() : null;
        $country = $countryCode !== ''
            ? Country::where('code', $countryCode)->first()
            : ($airport?->country);
        $text = $validated['title'].' '.($validated['snippet'] ?? '');

        // Trust is re-derived server-side from the publisher domain; the
        // client-supplied tier_label is never used for grade or learning.
        // Google News result URLs are news.google.com redirects, so for
        // those the publisher domain carried with the result is used;
        // for every other URL the host of the URL itself must match.
        $urlHost = strtolower((string) (parse_url($validated['url'], PHP_URL_HOST) ?: ''));
        $submittedDomain = strtolower(trim((string) ($validated['domain'] ?? '')));
        $effectiveDomain = ($urlHost === 'news.google.com' && $submittedDomain !== '')
            ? $submittedDomain
            : $urlHost;
        $tier = app(SourceTierEvaluator::class)->evaluate($effectiveDomain);
        $grade = match ($tier[0] ?? null) {
            1 => 'official_record',
            2, 3 => 'reputable_reporting',
            default => 'unverified_lead',
        };
        $isVerified = $grade !== 'unverified_lead';

        // Span the article date and the searched date: news reports are
        // warnings/follow-ups published days around the disruption, and
        // the claim checker only matches events covering the flight date.
        $articleDate = ! empty($validated['date']) ? Carbon::parse($validated['date'])->toDateString() : null;
        $searchDate = ! empty($validated['search_date']) ? Carbon::parse($validated['search_date'])->toDateString() : null;
        $startDate = $articleDate ?? now()->toDateString();
        $endDate = $articleDate;
        if ($articleDate && $searchDate) {
            $startDate = min($articleDate, $searchDate);
            $endDate = max($articleDate, $searchDate);
        }

        $event = EocEvent::create([
            'event_type' => $this->inferEventType($text),
            'description' => trim($validated['title'].(! empty($validated['snippet']) ? ' — '.$validated['snippet'] : '')),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'airport_id' => $airport?->id,
            'country_id' => $country?->id ?? $airport?->country_id,
            'scope' => $airport ? 'airport' : ($country ? 'country' : 'global'),
            'source_url' => $validated['url'],
            'source_name' => $validated['source'] ?? null,
            'grade' => $grade,
            'is_verified' => $isVerified,
        ]);

        AuditLog::record('create_eoc_from_live_search', 'EocEvent', $event->id, ['source_url' => $validated['url']]);

        // Learn: a human confirmed this publisher, so trust it in future
        // live searches at the server-derived tier (never for leads).
        if ($effectiveDomain !== '' && $tier !== null) {
            TrustedDomain::register($effectiveDomain, $tier[1], 'Confirmed in Live Event Search');
        }

        $dateParam = ! empty($validated['date']) ? Carbon::parse($validated['date'])->format('d/m/Y') : null;

        return redirect()->route('search.live', array_filter(['airport' => $code !== '' ? $code : null, 'country' => $countryCode !== '' ? $countryCode : null, 'date' => $dateParam]))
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
            if (! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                return null;
            }

            $day = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $month = str_pad($m[2], 2, '0', STR_PAD_LEFT);

            return "{$m[3]}-{$month}-{$day}";
        }

        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m)) {
            if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            $month = str_pad($m[2], 2, '0', STR_PAD_LEFT);
            $day = str_pad($m[3], 2, '0', STR_PAD_LEFT);

            return "{$m[1]}-{$month}-{$day}";
        }

        return null;
    }
}
