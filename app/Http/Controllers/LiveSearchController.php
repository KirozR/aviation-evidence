<?php

namespace App\Http\Controllers;

use App\Http\Controllers;
use App\Models\Airport;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\TrustedDomain;
use App\Services\Search\DisplayOnlySources;
use App\Services\Search\LiveSearchService;
use App\Services\Search\ReportTokenStore;
use App\Services\Search\SearchIntent;
use App\Services\Search\SearchIntentParser;
use App\Services\Search\SourceTierEvaluator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LiveSearchController extends Controller
{
    public function index(Request $request, LiveSearchService $liveSearch, SearchIntentParser $intentParser, ReportTokenStore $tokens)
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

        // Restore the exact report after an approval validation failure. The
        // token is flashed server-side only (never in the URL or old input);
        // no search, AI call or fresh token happens here.
        $restoreToken = trim((string) $request->session()->get('live_search_restore_token', ''));
        if ($question === '' && $restoreToken !== '') {
            $request->session()->forget('live_search_restore_token');
            $restored = $tokens->restoreResult($restoreToken, $request->user()?->id);
            if ($restored !== null) {
                $question = trim((string) ($restored['question'] ?? ''));
                $questionIntent = SearchIntent::fromArray((array) ($restored['intent'] ?? []));
                $questionResult = $restored;
                $result = $restored;
            }
        }

        if ($question !== '' && $questionResult === null) {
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
        } elseif ($question === '') {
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
            'date' => 'required|date',
            'search_date' => 'nullable|date',
            'snippet' => 'nullable|string|max:1000',
            'engine' => 'nullable|string|max:100',
        ], [
            'date.required' => 'A publication date is required to add a result to the EoC database. Undated results cannot be quick-saved; review them in a Live Search report instead.',
            'date.date' => 'Enter a valid publication date for this result.',
        ]);

        // Brave/display-only source rejection: these cannot be saved to EoC.
        $engineName = trim((string) ($validated['engine'] ?? ''));
        if (DisplayOnlySources::isDisplayOnlyEngineName($engineName)) {
            $code = strtoupper((string) ($validated['airport_code'] ?? ''));
            $countryCode = strtoupper((string) ($validated['country_code'] ?? ''));
            $backToSearch = array_filter(['airport' => $code !== '' ? $code : null, 'country' => $countryCode !== '' ? $countryCode : null, 'date' => $validated['date'] ?? null]);

            return redirect()->route('search.live', $backToSearch)
                ->with('error', DisplayOnlySources::BraveSaveRejection);
        }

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

        // Span the article's own publication date and the searched date:
        // news reports are warnings/follow-ups published days around the
        // disruption, and the claim checker only matches events covering
        // the flight date. A missing publication date is rejected by
        // validation above and is never replaced by today or the searched
        // date. The searched date only extends the span when both dates
        // are real; otherwise the record is anchored to the article date.
        $articleDate = Carbon::parse($validated['date'])->toDateString();
        $searchDate = ! empty($validated['search_date']) ? Carbon::parse($validated['search_date'])->toDateString() : null;
        $startDate = $articleDate;
        $endDate = $articleDate;
        if ($searchDate !== null) {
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

    /**
     * Human approval of a natural-language Live Search report: creates one
     * EoC record from the reviewed report's primary sources.
     *
     * The submitted report token is authoritative for the report's source
     * rows, suggested scope, candidate airports and country. Client-supplied
     * tier/domain/report details are ignored; grade and is_verified are
     * re-derived server-side from the stored publisher domain.
     */
    public function approveEoc(Request $request, ReportTokenStore $tokens)
    {
        try {
            return $this->approveEocOrFail($request, $tokens);
        } catch (ValidationException $e) {
            return $this->redirectAfterApprovalFailure($request, $tokens, $e);
        }
    }

    /**
     * Validation and save path for a report approval. A ValidationException
     * is caught by approveEoc() so the same report and token can be restored.
     */
    private function approveEocOrFail(Request $request, ReportTokenStore $tokens)
    {
        $validated = $request->validate([
            'report_token' => 'required|string|max:128',
            'reviewed' => 'accepted',
            'dates_confirmed' => 'required|in:accepted',
            'source_url' => 'required|string|max:1000',
            'event_type' => 'required|string|max:100',
            'description' => 'required|string|max:5000',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'scope' => 'required|in:airport,multiple_airports,country',
            'airports' => 'nullable|array',
            'airports.*' => 'string|size:3|alpha',
        ], [
            'reviewed.accepted' => 'Confirm that you reviewed the linked sources before adding this event to the EoC database.',
            'dates_confirmed.required' => 'Confirm that the start and end dates above are the event dates you reviewed (not merely source publication dates) before adding this event to the EoC database.',
            'dates_confirmed.in' => 'Confirm that the start and end dates above are the event dates you reviewed (not merely source publication dates) before adding this event to the EoC database.',
        ]);

        $token = (string) $validated['report_token'];
        $report = $tokens->get($token);
        if ($report === null || (int) ($report['user_id'] ?? 0) !== (int) $request->user()?->id) {
            throw ValidationException::withMessages([
                'report_token' => 'This report has expired or is not valid for your account. Run the question again and review the fresh report.',
            ]);
        }

        // The selected source must be one of the server report's primary
        // source rows. Never use posted source metadata for the record.
        $source = null;
        foreach (($report['sources'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowUrl = (string) ($row['url'] ?? '');
            $rowLink = (string) ($row['linkUrl'] ?? '');
            $submitted = (string) $validated['source_url'];
            if (($rowUrl !== '' && hash_equals($rowUrl, $submitted))
                || ($rowLink !== '' && hash_equals($rowLink, $submitted))) {
                $source = $row;
                break;
            }
        }
        if ($source === null) {
            throw ValidationException::withMessages([
                'source_url' => 'Choose a primary source from the reviewed report. Sources outside the report are not accepted.',
            ]);
        }

        // Brave/display-only source rejection: these cannot be saved to EoC.
        // Check both the matched source row and engine-based detection.
        $sourceEngine = (string) ($source['engine'] ?? '');
        if (DisplayOnlySources::isDisplayOnlyEngineName($sourceEngine)) {
            $sourceUrl = (string) ($source['url'] ?? '');
            throw ValidationException::withMessages([
                'source_url' => DisplayOnlySources::BraveSaveRejection,
            ]);
        }

        $scope = (string) $validated['scope'];

        $candidateCodes = array_map(
            fn ($code) => strtoupper((string) $code),
            (array) ($report['candidate_airport_codes'] ?? [])
        );
        $submittedCodes = array_values(array_unique(array_filter(array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            (array) ($validated['airports'] ?? [])
        ))));
        $selectedCodes = array_values(array_intersect($candidateCodes, $submittedCodes));
        if (count($selectedCodes) !== count($submittedCodes)) {
            throw ValidationException::withMessages([
                'airports' => 'Only airports listed in the reviewed report can be selected.',
            ]);
        }

        $airports = $selectedCodes === []
            ? collect()
            : Airport::whereIn('iata_code', $selectedCodes)->get()->keyBy(fn ($airport) => strtoupper((string) $airport->iata_code));
        if ($airports->count() !== count($selectedCodes)) {
            throw ValidationException::withMessages([
                'airports' => 'One or more selected airports no longer exist in the reference data.',
            ]);
        }

        if ($scope === 'airport' && count($selectedCodes) !== 1) {
            throw ValidationException::withMessages([
                'airports' => 'Select exactly one airport for single-airport scope.',
            ]);
        }
        if ($scope === 'multiple_airports' && count($selectedCodes) < 2) {
            throw ValidationException::withMessages([
                'airports' => 'Select at least two airports for multiple-airport scope.',
            ]);
        }

        $country = null;
        if ($scope === 'country') {
            $countryCode = strtoupper(trim((string) ($report['country_code'] ?? '')));
            $country = $countryCode !== '' ? Country::where('code', $countryCode)->first() : null;
            if ($country === null) {
                throw ValidationException::withMessages([
                    'scope' => 'Whole-country scope requires a country from the reviewed report.',
                ]);
            }
            if (! $request->boolean('country_scope_ack')) {
                throw ValidationException::withMessages([
                    'country_scope_ack' => 'Acknowledge that whole-country scope covers all airports in '.$country->name.'.',
                ]);
            }
        }

        // Event dates come only from the reviewer's posted values; the
        // report's suggested_scope dates and source publication dates are
        // advisory prefill only and are never substituted server-side.
        $startDate = Carbon::parse($validated['start_date'])->toDateString();
        $endDate = ! empty($validated['end_date']) ? Carbon::parse($validated['end_date'])->toDateString() : null;
        if ($endDate !== null && $endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => 'End date cannot be before start date.',
            ]);
        }

        // Grade is derived from the stored source row's publisher domain;
        // client-posted tier_label/domain/grade/is_verified are never read.
        [$grade, $isVerified, $effectiveDomain, $tier] = $this->deriveSourceGrade($source);

        $sourceUrl = (string) $source['url'];
        if (EocEvent::where('source_url', $sourceUrl)->exists()) {
            // Keep the token valid: the reviewer may choose another primary
            // source or correct the event without re-running the search.
            $request->session()->flash('live_search_restore_token', $token);

            return redirect()->route('search.live')
                ->withInput($this->approvalOldInput($request))
                ->with('success', 'This source is already in the EoC database. No new record was added; the report is still available so you can choose another source or correct the details.');
        }

        $publisher = trim((string) ($source['publisher'] ?? ''));
        $sourceName = $publisher !== '' && $publisher !== 'Publisher not identified'
            ? $publisher
            : (trim((string) ($source['publisherDomain'] ?? '')) ?: null);

        $attributes = [
            'event_type' => trim((string) $validated['event_type']),
            'description' => trim((string) $validated['description']),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'source_url' => $sourceUrl,
            'source_name' => $sourceName,
            'grade' => $grade,
            'is_verified' => $isVerified,
        ];

        if ($scope === 'airport') {
            $attributes['scope'] = 'airport';
            $attributes['airport_id'] = $airports[$selectedCodes[0]]->id;
            $attributes['country_id'] = null;
            $attributes['affected_airports'] = null;
        } elseif ($scope === 'multiple_airports') {
            // EoC's stored scope vocabulary has no "multiple airports"; the
            // airport scope plus the affected_airports list binds it to the
            // chosen airports only (no country-wide match).
            $attributes['scope'] = 'airport';
            $attributes['airport_id'] = $airports[$selectedCodes[0]]->id;
            $attributes['country_id'] = null;
            $attributes['affected_airports'] = $selectedCodes;
        } else {
            $attributes['scope'] = 'country';
            $attributes['airport_id'] = null;
            $attributes['country_id'] = $country->id;
            $attributes['affected_airports'] = $selectedCodes !== [] ? $selectedCodes : null;
        }

        $event = EocEvent::create($attributes);
        $tokens->forget($token);

        AuditLog::record('create_eoc_from_live_search_approval', 'EocEvent', $event->id, [
            'source_url' => $sourceUrl,
            'event_type' => $event->event_type,
            'scope' => $event->scope,
            'requested_scope' => $scope,
            'grade' => $event->grade,
            'is_verified' => $event->is_verified,
            'airports' => $selectedCodes,
            'country_id' => $event->country_id,
        ]);

        // Learn only the server-derived trusted publisher tier; unverified
        // leads and platform hosts are never learned.
        if ($effectiveDomain !== '' && $tier !== null) {
            TrustedDomain::register($effectiveDomain, $tier[1], 'Confirmed in Live Event Search');
        }

        return redirect()->route('search.live')
            ->with('success', 'Event added to the EoC database after human approval.');
    }

    /**
     * Send a failed approval back to the same report. The token is flashed in
     * the server-side session only when it is still valid for this user; the
     * report is rehydrated by index() without a search or a fresh token.
     */
    private function redirectAfterApprovalFailure(Request $request, ReportTokenStore $tokens, ValidationException $e)
    {
        $token = trim((string) $request->input('report_token', ''));
        $userId = $request->user()?->id;
        $report = $tokens->get($token);

        if ($report !== null && $userId !== null && (int) ($report['user_id'] ?? 0) === (int) $userId) {
            $request->session()->flash('live_search_restore_token', $token);
        }

        return redirect()->route('search.live')
            ->withInput($this->approvalOldInput($request))
            ->withErrors($e->errors());
    }

    /**
     * Whitelist of approval fields safe to re-render after a failure. Trust
     * fields (tier, grade, domain, is_verified) and the token are never
     * flashed as old input.
     *
     * @return array<string, mixed>
     */
    private function approvalOldInput(Request $request): array
    {
        $limits = [
            'reviewed' => 1,
            'dates_confirmed' => 20,
            'source_url' => 1000,
            'event_type' => 100,
            'description' => 5000,
            'start_date' => 10,
            'end_date' => 10,
            'scope' => 20,
            'country_scope_ack' => 1,
        ];

        $input = [];
        foreach ($limits as $key => $limit) {
            $value = $request->input($key);
            if (is_scalar($value)) {
                $input[$key] = mb_substr((string) $value, 0, $limit);
            }
        }

        $airports = $request->input('airports');
        if (is_array($airports)) {
            $input['airports'] = array_values(array_filter(array_map(
                fn ($code) => is_scalar($code) ? strtoupper(trim((string) $code)) : '',
                $airports
            ), fn ($code) => $code !== ''));
        }

        return $input;
    }

    /**
     * Re-derive the stored EoC grade from a server-side report source row.
     *
     * @param  array<string, mixed>  $source
     * @return array{0: string, 1: bool, 2: string, 3: array{0: int, 1: string}|null}
     */
    private function deriveSourceGrade(array $source): array
    {
        $url = (string) ($source['url'] ?? '');
        $urlHost = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $publisherDomain = strtolower(trim((string) ($source['publisherDomain'] ?? '')));
        $resolved = (bool) ($source['publisherResolved'] ?? false);

        // Google News and other platform links carry the real publisher
        // domain in the report row; server-resolved publishers are used as
        // stored. Unresolved platform hosts fall through to the URL host and
        // are blocked by PlatformDomainGuard.
        $effectiveDomain = ($resolved && $publisherDomain !== '') ? $publisherDomain : $urlHost;
        $tier = app(SourceTierEvaluator::class)->evaluate($effectiveDomain);

        $grade = match ($tier[0] ?? null) {
            1 => 'official_record',
            2, 3 => 'reputable_reporting',
            default => 'unverified_lead',
        };

        return [$grade, $grade !== 'unverified_lead', $effectiveDomain, $tier];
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
