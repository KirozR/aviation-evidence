<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Short-lived, single-purpose server-side token for the human approval of a
 * natural-language Live Search report.
 *
 * The token binds the rendered report to the authenticated user and keeps the
 * authoritative facts on the server (intent, primary report source rows,
 * suggested scope, candidate airports and target country). The approval POST
 * only submits a token and the human's edits/choices; it never trusts posted
 * tiers, domains, report source fields, dates or airport names. Tokens are
 * removed after a successful approval so the same report cannot be replayed.
 */
class ReportTokenStore
{
    private const CachePrefix = 'live-search:report-token:';

    private const TtlMinutes = 60;

    /**
     * Issue a token for a generated report. Returns the opaque token string.
     *
     * The optional display payload is the rendered question result (report,
     * sources, local events) stored server-side so a failed approval
     * validation can restore the exact report and token without re-running
     * the search or the AI synthesis.
     *
     * @param  array<string, mixed>  $displayPayload
     */
    public function issue(SearchIntent $intent, array $report, ?int $userId, array $displayPayload = []): string
    {
        $token = Str::random(64);

        Cache::put(
            self::CachePrefix.$token,
            $this->buildPayload($intent, $report, $userId, $displayPayload),
            now()->addMinutes(self::TtlMinutes)
        );

        return $token;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $token): ?array
    {
        if (! $this->isWellFormed($token)) {
            return null;
        }

        $data = Cache::get(self::CachePrefix.$token);

        return is_array($data) ? $data : null;
    }

    public function forget(string $token): void
    {
        if ($this->isWellFormed($token)) {
            Cache::forget(self::CachePrefix.$token);
        }
    }

    /**
     * Rehydrate the exact report rendered when the token was issued, bound to
     * the same user and with the same token and approval form data. Returns
     * null when the token is unknown, expired, consumed, belongs to another
     * user or carries no display snapshot (older token).
     *
     * @return array<string, mixed>|null
     */
    public function restoreResult(string $token, ?int $userId): ?array
    {
        $data = $this->get($token);
        if ($data === null || $userId === null || (int) ($data['user_id'] ?? 0) !== (int) $userId) {
            return null;
        }

        $display = $data['display'] ?? null;
        if (! is_array($display) || ! is_array($display['report'] ?? null)) {
            return null;
        }

        $display['report_token'] = $token;
        $display['approval'] = [
            'candidate_airports' => $data['candidate_airports'] ?? [],
            'suggested_airports' => $data['suggested_airports'] ?? [],
            'country_code' => $data['country_code'] ?? null,
            'country_name' => $data['country_name'] ?? null,
            'ttl_minutes' => self::TtlMinutes,
        ];

        return $display;
    }

    public function ttlMinutes(): int
    {
        return self::TtlMinutes;
    }

    private function isWellFormed(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9]{32,128}$/', $token) === 1;
    }

    /**
     * @param  array<string, mixed>  $displayPayload
     * @return array<string, mixed>
     */
    private function buildPayload(SearchIntent $intent, array $report, ?int $userId, array $displayPayload = []): array
    {
        $sources = [];
        foreach (($report['sources'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $sources[] = [
                'source_id' => (string) ($row['source_id'] ?? ''),
                'group_id' => (string) ($row['group_id'] ?? ''),
                'is_group_primary' => (bool) ($row['is_group_primary'] ?? true),
                'title' => (string) ($row['title'] ?? ''),
                'url' => $url,
                'linkUrl' => (string) ($row['linkUrl'] ?? $url),
                'publisher' => (string) ($row['publisher'] ?? ''),
                'publisherDomain' => (string) ($row['publisherDomain'] ?? ''),
                'publisherResolved' => (bool) ($row['publisherResolved'] ?? false),
                'source' => (string) ($row['source'] ?? ''),
                'domain' => (string) ($row['domain'] ?? ''),
                'tier' => (int) ($row['tier'] ?? 4),
                'tierLabel' => (string) ($row['tierLabel'] ?? 'Unverified'),
                'date' => $row['date'] ?? null,
                'dateMissing' => (bool) ($row['dateMissing'] ?? empty($row['date'])),
                'snippet' => (string) ($row['snippet'] ?? ''),
                'engine' => (string) ($row['engine'] ?? ''),
            ];
        }

        $suggestedAirports = array_values(array_unique(array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            array_filter((array) ($report['suggested_scope']['airports'] ?? []), fn ($code) => trim((string) $code) !== '')
        )));

        $candidates = $this->candidateAirports($intent, $report, $suggestedAirports);
        $candidateCodes = array_map(fn ($a) => $a['iata'], $candidates);

        $country = $this->resolveCountry($intent);

        return [
            'user_id' => $userId,
            'question' => $intent->question,
            'intent' => $intent->toArray(),
            'target_label' => (string) ($report['target_label'] ?? ''),
            'suggested_scope' => (array) ($report['suggested_scope'] ?? []),
            'suggested_airports' => $suggestedAirports,
            'candidate_airports' => $candidates,
            'candidate_airport_codes' => $candidateCodes,
            'country_id' => $country?->id,
            'country_code' => $country?->code,
            'country_name' => $country?->name,
            'date_range' => (array) ($report['date_range'] ?? []),
            'sources' => $sources,
            'source_groups' => (array) ($report['source_groups'] ?? []),
            'display' => $this->displaySnapshot($displayPayload),
            'issued_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Keep only the cache-safe render payload keys; the token and approval
     * metadata are rebuilt from the authoritative token data on restore.
     *
     * Display-only rows (Brave results) must never enter the token snapshot
     * as they cannot be saved and are not part of the saveable evidence.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function displaySnapshot(array $payload): array
    {
        $keys = [
            'airportCode', 'airportName', 'countryCode', 'countryName', 'countryMode',
            'date', 'results', 'totalFound', 'perEngine', 'engineErrors',
            'filteredOutCount', 'localEvents', 'analysis', 'searchedAt', 'intent',
            'report', 'scopeProbe', 'question',
        ];

        $snapshot = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                $snapshot[$key] = $payload[$key];
            }
        }

        // Exclude display-only keys entirely - they are never cached or stored
        // See DisplayOnlySources::BraveLimitation for terms-compliance rationale.
        foreach (['displayOnlyResults', 'displayOnlyProbeResults', 'displayOnlyPerEngine'] as $displayKey) {
            unset($snapshot[$displayKey]);
        }

        // Ensure no Brave/display-only rows leak into report sources
        if (isset($snapshot['report']['sources']) && is_array($snapshot['report']['sources'])) {
            $snapshot['report']['sources'] = array_values(array_filter(
                $snapshot['report']['sources'],
                fn ($row) => is_array($row) && ! DisplayOnlySources::isDisplayOnlyRow($row)
            ));
        }

        return $snapshot;
    }

    /**
     * Airports a human may select for this report: the question's target
     * airport(s), the suggested scope airports and every airport the report
     * identified, in that order. Only airports that exist in the reference
     * data are offered.
     *
     * @param  list<string>  $suggestedAirports
     * @return list<array{iata: string, name: string, is_primary_supported: bool, is_probe_only: bool}>
     */
    private function candidateAirports(SearchIntent $intent, array $report, array $suggestedAirports): array
    {
        $names = [];
        $airportFlags = [];

        foreach (($report['affected_airports'] ?? []) as $affected) {
            $iata = strtoupper(trim((string) ($affected['iata'] ?? '')));
            if ($iata !== '') {
                $names[$iata] = (string) ($affected['name'] ?? '');
                $airportFlags[$iata] = [
                    'is_primary_supported' => $affected['is_primary_supported'] ?? false,
                    'is_probe_only' => $affected['is_probe_only'] ?? false,
                ];
            }
        }

        $ordered = [];
        foreach ($intent->airports as $airport) {
            $iata = strtoupper(trim((string) ($airport['iata'] ?? '')));
            if ($iata === '') {
                continue;
            }
            if (($names[$iata] ?? '') === '') {
                $names[$iata] = (string) ($airport['name'] ?? '');
            }
            $ordered[] = $iata;
        }
        foreach ($suggestedAirports as $iata) {
            $ordered[] = $iata;
        }
        foreach (array_keys($names) as $iata) {
            $ordered[] = $iata;
        }
        $ordered = array_values(array_unique($ordered));

        if ($ordered === []) {
            return [];
        }

        $dbAirports = Airport::whereIn('iata_code', $ordered)
            ->get(['iata_code', 'name'])
            ->keyBy(fn ($airport) => strtoupper((string) $airport->iata_code));

        $candidates = [];
        foreach ($ordered as $iata) {
            if (! isset($dbAirports[$iata])) {
                continue;
            }
            $name = trim((string) ($names[$iata] ?? ''));
            $candidate = [
                'iata' => $iata,
                'name' => $name !== '' ? $name : (string) $dbAirports[$iata]->name,
            ];
            // Preserve primary support and probe-only flags from affected_airports
            if (isset($airportFlags[$iata])) {
                $candidate['is_primary_supported'] = $airportFlags[$iata]['is_primary_supported'];
                $candidate['is_probe_only'] = $airportFlags[$iata]['is_probe_only'];
            } else {
                // Default to false for airports not in affected_airports
                $candidate['is_primary_supported'] = false;
                $candidate['is_probe_only'] = false;
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    private function resolveCountry(SearchIntent $intent): ?Country
    {
        $code = strtoupper(trim((string) ($intent->countryCode ?? '')));
        if ($code === '') {
            $code = strtoupper(trim((string) ($intent->airports[0]['countryCode'] ?? '')));
        }
        if ($code === '' && ! empty($intent->airports[0]['iata'])) {
            $airport = Airport::with('country')->where('iata_code', strtoupper((string) $intent->airports[0]['iata']))->first();
            $code = strtoupper((string) ($airport?->country?->code ?? ''));
        }

        return $code !== '' ? Country::where('code', $code)->first() : null;
    }
}
