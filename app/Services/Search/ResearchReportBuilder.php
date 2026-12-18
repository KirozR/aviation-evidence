<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use Carbon\Carbon;

/**
 * Deterministic, source-bound research report for natural-language Live
 * Search questions. No LLM is called: every statement is derived from the
 * kept sources, the parsed intent and the local EoC database. The suggested
 * EoC scope is advisory only — nothing is saved without explicit human
 * approval (that approval flow is not part of this report).
 */
class ResearchReportBuilder
{
    public function __construct(
        private ?StoryGrouper $grouper = null,
    ) {
        $this->grouper ??= new StoryGrouper;
    }

    /**
     * Uppercase acronyms that exist as IATA codes somewhere but are ordinary
     * words/abbreviations in news text.
     *
     * @var list<string>
     */
    private const StopWords = [
        'THE', 'CAN', 'FOR', 'AND', 'ARE', 'WAS', 'WERE', 'HAS', 'HAVE', 'ONE',
        'TWO', 'NEW', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC',
        'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN', 'GMT', 'UTC', 'ALL',
        'OUT', 'OFF', 'NOW', 'GET', 'GOT', 'SAID', 'SAYS', 'ATC', 'USA', 'UAE',
        'API', 'CEO', 'CFO', 'PDF', 'FAQ', 'VIP', 'UK', 'EU', 'UN', 'UK.', 'U.S',
    ];

    /**
     * @param  list<array<string, mixed>>  $results  Kept primary results (already filtered/ranked).
     * @param  list<array<string, mixed>>  $localEvents  Local EoC events from the payload.
     * @param  list<array<string, mixed>>  $probeResults  Kept country-scope probe results (not primary evidence).
     * @param  array<string, string>  $engineErrors
     * @param  list<array<string, mixed>>  $displayOnlyResults  Brave/display-only rows to include in sources (tagged as displayOnly).
     * @return array<string, mixed>
     */
    public function build(
        SearchIntent $intent,
        array $results,
        array $localEvents = [],
        array $probeResults = [],
        array $engineErrors = [],
        bool $probeSearched = false,
        int $filteredOut = 0,
        array $displayOnlyResults = [],
    ): array {
        $primary = $intent->airports[0] ?? null;
        $primaryIata = $primary['iata'] ?? null;
        $targetCountryCode = $intent->countryCode;
        $targetCountryName = $intent->countryName;

        $targetLabel = $this->targetLabel($intent);
        $dateLabel = $this->dateLabel($intent);

        // Group syndicated/duplicate copies into story groups. Every source
        // row stays in the flat list; grouping only adds ids/roles and drives
        // trust counts. Probe results are grouped separately and never mixed
        // into the primary story groups.
        //
        // On dated searches, undated Local/Unverified rows stay visible but
        // separate: they never count as publication-window matches, evidence
        // groups, suggested event dates, confidence or approval candidates.
        // Undated Official/Reputable rows stay inline flagged as undated;
        // they can support airport/scope wording but still never date claims.
        //
        // Display-only results (Brave) are marked early and merged into the
        // grouping pool so they can group with dated results. They are tagged
        // displayOnly/saveable=false and never stored or cached.
        $isDatedSearch = $intent->dateFrom !== null;
        $primaryPool = $results;
        $separateUndated = [];
        if ($isDatedSearch) {
            $primaryPool = [];
            foreach ($results as $row) {
                $dateMissing = (bool) ($row['dateMissing'] ?? empty($row['date']));
                if ($dateMissing && (int) ($row['tier'] ?? 4) >= 3) {
                    $separateUndated[] = $row;

                    continue;
                }
                $primaryPool[] = $row;
            }
        }

        // Mark display-only results early for grouping. Dated ones merge into the pool,
        // undated ones go to undated_sources. They are tagged displayOnly/saveable=false.
        $undatedSources = [];
        foreach ($displayOnlyResults as $row) {
            $rowWithFlag = array_merge($row, ['displayOnly' => true, 'saveable' => false]);
            if (empty($row['date'])) {
                // Undated display-only results go to undated_sources
                $undatedSources[] = $this->mapSource($rowWithFlag, false, false);
            } else {
                // Dated display-only results merge into primary pool for grouping
                $primaryPool[] = $rowWithFlag;
            }
        }

        // Process regular undated sources from dated searches
        $undatedSources = array_values(array_filter(
            array_merge(
                array_map(fn ($r) => $this->mapSource($r, false, false), $separateUndated),
                $undatedSources
            ),
            fn ($r) => $r !== null
        ));
        $undatedCount = count($undatedSources);

        $grouped = $this->grouper->group($primaryPool);
        $results = $grouped['sources'];
        $groups = $grouped['groups'];

        $probeGrouped = $this->grouper->group($probeResults);
        $probeResults = $probeGrouped['sources'];
        $probeGroups = $probeGrouped['groups'];

        $byTier = ['Official' => 0, 'Reputable' => 0, 'Local news' => 0, 'Unverified' => 0];
        foreach ($results as $result) {
            $label = (string) ($result['tierLabel'] ?? 'Unverified');
            $byTier[$label] = ($byTier[$label] ?? 0) + 1;
        }

        $byTierGroups = ['Official' => 0, 'Reputable' => 0, 'Local news' => 0, 'Unverified' => 0];
        foreach ($groups as $group) {
            $label = (string) ($group['primary']['tierLabel'] ?? 'Unverified');
            $byTierGroups[$label] = ($byTierGroups[$label] ?? 0) + 1;
        }

        // sourceCount includes all sources including display-only ones in results
        $sourceCount = count($results);
        $groupCount = count($groups);

        $sources = array_map(fn ($r) => $this->mapSource($r, true), $results);
        $sourceGroups = array_map(fn ($g) => $this->mapGroup($g, true), $groups);
        $probeSources = array_map(fn ($r) => $this->mapSource($r, false), $probeResults);
        $probeSourceGroups = array_map(fn ($g) => $this->mapGroup($g, false), $probeGroups);

        $airports = $this->airportCatalogue();
        $support = $this->airportSupport($primary, $groups, $probeGroups, $airports);
        $affectedAirports = $this->formatAffectedAirports($support, $targetCountryCode, $airports);

        $scopeSignals = $this->scopeSignals($results, $probeResults, $targetCountryName);
        $sameCountrySupported = array_values(array_filter(
            $affectedAirports,
            fn ($a) => ($targetCountryCode === null || $a['same_country'])
                && ($a['source_count'] > 0 || $a['probe_source_count'] > 0)
                && $a['iata'] !== $primaryIata
        ));
        $sameCountryCodes = array_map(fn ($a) => $a['iata'], $sameCountrySupported);

        // Only dated primary groups feed event-date suggestions and confidence.
        $datedGroups = array_values(array_filter($groups, fn ($g) => ! empty($g['primary']['date'])));
        $sourceDates = array_values(array_filter(array_map(fn ($g) => $g['primary']['date'] ?? null, $datedGroups)));
        sort($sourceDates);
        $missingDateGroups = count($groups) - count($datedGroups);
        $missingDateCount = $missingDateGroups + $undatedCount;
        $primarySourceDates = [
            'earliest' => $sourceDates[0] ?? null,
            'latest' => $sourceDates[count($sourceDates) - 1] ?? null,
            'missing_count' => $missingDateCount,
        ];

        $countryMentioned = $targetCountryName !== null
            && $this->combinedText($results) !== ''
            && stripos($this->combinedText($results), $targetCountryName) !== false;
        $countrySupport = [
            'country' => $targetCountryName,
            'code' => $targetCountryCode,
            'supported' => $countryMentioned || $scopeSignals !== [] || ($intent->isCountryOnly() && $results !== []),
            'name_mentioned' => $countryMentioned,
            'scope_wording' => $scopeSignals,
        ];

        $suggestion = $this->scopeSuggestion(
            $intent,
            $primary,
            $results,
            $probeResults,
            $probeSearched,
            $scopeSignals,
            $sameCountryCodes,
            $affectedAirports,
            $primarySourceDates,
        );

        $datedByTierGroups = ['Official' => 0, 'Reputable' => 0, 'Local news' => 0, 'Unverified' => 0];
        foreach ($datedGroups as $group) {
            $label = (string) ($group['primary']['tierLabel'] ?? 'Unverified');
            $datedByTierGroups[$label] = ($datedByTierGroups[$label] ?? 0) + 1;
        }

        $confidence = $this->confidence($datedByTierGroups, count($datedGroups), $missingDateCount);
        $gaps = $this->gaps(
            $intent,
            $results,
            $byTierGroups,
            $localEvents,
            $probeSearched,
            $probeResults,
            $engineErrors,
            $sourceDates,
            $groupCount,
            $missingDateCount,
            $undatedCount,
            count($displayOnlyResults),
        );

        if ($results === [] && $undatedCount === 0) {
            $summary = "No source-backed matches were found for {$targetLabel}{$dateLabel} in the live sources searched.".$this->askedAboutSuffix($intent);
        } elseif ($results === []) {
            $summary = "{$undatedCount} source(s) carry no publication date and matched {$targetLabel}{$dateLabel}; they are listed separately under Date not stated and cannot confirm the searched date.".$this->askedAboutSuffix($intent);
        } else {
            $summary = "{$groupCount} story group(s) ({$sourceCount} source row(s)) matched {$targetLabel}{$dateLabel}: ".$this->tierBreakdown($byTierGroups).'. Each group counts once for trust; duplicate or syndicated copies in a group are not independent confirmation. The sources are listed below with their publisher and tier; the report describes what the sources say and leaves the event decision to a human assessor.'
                .($undatedCount > 0 ? " {$undatedCount} additional source(s) carry no publication date and are listed separately; they are not counted as evidence." : '')
                .$this->askedAboutSuffix($intent);
        }

        return [
            'status' => ($results !== [] || $undatedCount > 0) ? 'ok' : 'no_sources',
            'target_label' => $targetLabel,
            'date_label' => $dateLabel,
            'asked_about' => $intent->eventTypes,
            'scope_question' => $intent->scopeQuestion,
            'summary' => $summary,
            'counts' => [
                'total' => $sourceCount,
                'total_sources' => $sourceCount,
                'total_groups' => $groupCount,
                'by_tier' => $byTier,
                'by_tier_groups' => $byTierGroups,
                'probe_total' => count($probeResults),
                'probe_groups' => count($probeGroups),
                'undated_total' => $undatedCount,
                'filtered_out' => $filteredOut,
                'display_only_total' => count($displayOnlyResults),
            ],
            'by_tier' => $byTier,
            'by_tier_groups' => $byTierGroups,
            'source_dates' => $primarySourceDates,
            'date_range' => [
                'asked_from' => $intent->dateFrom,
                'asked_to' => $intent->dateTo,
                'event_from' => $suggestion['date_from'],
                'event_to' => $suggestion['date_to'],
                'dates_from_sources' => $intent->dateFrom === null && $primarySourceDates['earliest'] !== null,
            ],
            'affected_airports' => $affectedAirports,
            'country_region' => $countrySupport,
            'confidence' => $confidence,
            'gaps' => $gaps,
            'suggested_scope' => $suggestion,
            'sources' => $sources,
            'source_groups' => $sourceGroups,
            'undated_sources' => $undatedSources,
            'probe' => [
                'searched' => $probeSearched,
                'country' => $probeSearched ? $targetCountryName : null,
                'reason' => $probeSearched
                    ? 'The question asked whether other airports were affected; a country-scope probe was run.'
                    : null,
                'results' => $probeSources,
                'source_groups' => $probeSourceGroups,
                'note' => 'Scope-probe results are context only and are not primary evidence.',
            ],
            'ai' => $this->aiStatus(),
            'engine_errors' => $engineErrors,
            'local_eoc' => [
                'count' => count($localEvents),
                'verified_count' => count(array_filter($localEvents, fn ($e) => ($e['grade'] ?? '') !== 'unverified_lead')),
            ],
        ];
    }

    /**
     * @return array{status: string, label: string, message: string}
     */
    private function aiStatus(): array
    {
        $enabled = (bool) config('services.live_search.ai_analysis', false);
        $hostedEnabled = (bool) config('services.nvidia_ai_enabled', true);
        $keyConfigured = trim((string) config('services.nemotron_decision.key', '')) !== '';

        if (! $enabled) {
            return [
                'status' => 'disabled',
                'label' => 'AI analysis disabled',
                'message' => 'AI analysis is disabled. No AI summary, opinion or generated claim was produced; this is a deterministic, source-only report.',
            ];
        }

        if (! $hostedEnabled) {
            return [
                'status' => 'unavailable',
                'label' => 'AI analysis unavailable',
                'message' => 'AI analysis is enabled but hosted AI is disabled, so no AI summary was produced. This is a deterministic, source-only report.',
            ];
        }

        if (! $keyConfigured) {
            return [
                'status' => 'unavailable',
                'label' => 'AI analysis unavailable',
                'message' => 'AI analysis is enabled but the Perplexity/NVIDIA decision API key is not configured, so no AI summary was produced. This is a deterministic, source-only report.',
            ];
        }

        return [
            'status' => 'not_used',
            'label' => 'AI analysis not used',
            'message' => 'AI analysis is enabled but is not used in this report. This is a deterministic, source-only report; no AI opinion was generated.',
        ];
    }

    private function targetLabel(SearchIntent $intent): string
    {
        $primary = $intent->airports[0] ?? null;
        if ($primary !== null) {
            $name = $primary['name'] ?? '';
            $suffix = $name !== '' && $name !== $primary['iata'] ? " ({$name})" : '';

            return "{$primary['iata']}{$suffix}";
        }

        if ($intent->countryName !== null) {
            return "{$intent->countryName} (country-wide)";
        }

        return 'your question';
    }

    private function dateLabel(SearchIntent $intent): string
    {
        if ($intent->dateFrom === null || $intent->dateFrom === '') {
            return '';
        }
        if ($intent->dateTo !== null && $intent->dateTo !== $intent->dateFrom) {
            return ' from '.$this->formatDate($intent->dateFrom).' to '.$this->formatDate($intent->dateTo);
        }

        return ' on '.$this->formatDate($intent->dateFrom);
    }

    private function formatDate(string $iso): string
    {
        return Carbon::parse($iso)->format('j F Y');
    }

    private function askedAboutSuffix(SearchIntent $intent): string
    {
        if ($intent->eventTypes === []) {
            return '';
        }

        return ' Asked about: '.implode(', ', $intent->eventTypes).'.';
    }

    /**
     * @param  array<string, int>  $byTier
     */
    private function tierBreakdown(array $byTier): string
    {
        $parts = [];
        foreach (['Official', 'Reputable', 'Local news', 'Unverified'] as $label) {
            if (($byTier[$label] ?? 0) > 0) {
                $parts[] = "{$byTier[$label]} {$label}";
            }
        }

        return $parts === [] ? 'no tiered sources' : implode(', ', $parts);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function mapSource(array $result, bool $primaryEvidence, ?bool $scopeProbe = null): array
    {
        $dateMissing = $result['dateMissing'] ?? empty($result['date']);
        $isDisplayOnly = (bool) ($result['displayOnly'] ?? false);

        return [
            'source_id' => (string) ($result['source_id'] ?? ''),
            'group_id' => (string) ($result['group_id'] ?? ''),
            'is_group_primary' => (bool) ($result['is_group_primary'] ?? true),
            'title' => (string) ($result['title'] ?? ''),
            'url' => (string) ($result['url'] ?? ''),
            'linkUrl' => (string) ($result['linkUrl'] ?? $result['url'] ?? ''),
            'publisher' => (string) ($result['publisherName'] ?? $result['source'] ?? ''),
            'publisherDomain' => (string) ($result['publisherDomain'] ?? $result['domain'] ?? ''),
            'publisherResolved' => (bool) ($result['publisherResolved'] ?? true),
            'source' => (string) ($result['source'] ?? ''),
            'domain' => (string) ($result['domain'] ?? ''),
            'tier' => (int) ($result['tier'] ?? 4),
            'tierLabel' => (string) ($result['tierLabel'] ?? 'Unverified'),
            'date' => $result['date'] ?? null,
            'dateMissing' => (bool) $dateMissing,
            'snippet' => (string) ($result['snippet'] ?? ''),
            'engine' => (string) ($result['engine'] ?? ''),
            'isPrimaryEvidence' => $primaryEvidence && ! $isDisplayOnly,
            'scopeProbe' => $scopeProbe ?? ! $primaryEvidence,
            'displayOnly' => $isDisplayOnly,
            'saveable' => ! $isDisplayOnly,
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function mapGroup(array $group, bool $primaryEvidence): array
    {
        $alternates = array_values(array_filter((array) ($group['alternates'] ?? []), 'is_array'));

        return [
            'group_id' => (string) ($group['group_id'] ?? ''),
            'primary_source_id' => (string) ($group['primary_source_id'] ?? ''),
            'source_ids' => array_values(array_map('strval', (array) ($group['source_ids'] ?? []))),
            'source_count' => (int) ($group['source_count'] ?? 0),
            'primary' => is_array($group['primary'] ?? null) ? $this->mapSource($group['primary'], $primaryEvidence) : null,
            'alternates' => array_map(fn ($row) => $this->mapSource($row, $primaryEvidence), $alternates),
        ];
    }

    /**
     * @return array<string, array{name: string, city: ?string, countryCode: ?string}>
     */
    private function airportCatalogue(): array
    {
        $countries = Country::pluck('code', 'id');
        $catalogue = [];
        foreach (Airport::get(['iata_code', 'name', 'city', 'country_id']) as $airport) {
            $code = strtoupper(trim((string) $airport->iata_code));
            if ($code === '') {
                continue;
            }
            $catalogue[$code] = [
                'name' => (string) $airport->name,
                'city' => $airport->city !== null && $airport->city !== '' ? (string) $airport->city : null,
                'countryCode' => $countries[$airport->country_id] ?? null,
            ];
        }

        return $catalogue;
    }

    /**
     * Count airport support by story group (source_count) and by source row
     * (source_row_count) so syndicated copies never inflate evidence.
     *
     * @param  list<array<string, mixed>>  $primaryGroups
     * @param  list<array<string, mixed>>  $probeGroups
     * @param  array<string, array{name: string, city: ?string, countryCode: ?string}>  $catalogue
     * @return array<string, array{iata: string, name: string, source_count: int, source_row_count: int, probe_source_count: int, probe_source_row_count: int}>
     */
    private function airportSupport(?array $primary, array $primaryGroups, array $probeGroups, array $catalogue): array
    {
        $stop = array_flip(self::StopWords);
        $support = [];

        $ensure = function (string $code) use (&$support, $catalogue): void {
            if (! isset($support[$code])) {
                $support[$code] = [
                    'iata' => $code,
                    'name' => $catalogue[$code]['name'] ?? $code,
                    'source_count' => 0,
                    'source_row_count' => 0,
                    'probe_source_count' => 0,
                    'probe_source_row_count' => 0,
                ];
            }
        };

        if ($primary !== null) {
            $ensure($primary['iata']);
        }

        $collect = function (array $groups, bool $isProbe) use (&$support, $catalogue, $stop, $primary, $ensure) {
            foreach ($groups as $group) {
                $members = array_merge(
                    is_array($group['primary'] ?? null) ? [$group['primary']] : [],
                    array_values(array_filter((array) ($group['alternates'] ?? []), 'is_array'))
                );

                $groupCodes = [];
                foreach ($members as $result) {
                    foreach ($this->mentionedAirportCodes($result, $primary, $catalogue, $stop) as $code) {
                        $ensure($code);
                        $groupCodes[$code] = true;
                        if ($isProbe) {
                            $support[$code]['probe_source_row_count']++;
                        } else {
                            $support[$code]['source_row_count']++;
                        }
                    }
                }

                foreach (array_keys($groupCodes) as $code) {
                    if ($isProbe) {
                        $support[$code]['probe_source_count']++;
                    } else {
                        $support[$code]['source_count']++;
                    }
                }
            }
        };

        $collect($primaryGroups, false);
        $collect($probeGroups, true);

        return $support;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>|null  $primary
     * @param  array<string, array{name: string, city: ?string, countryCode: ?string}>  $catalogue
     * @param  array<string, int>  $stop
     * @return list<string>
     */
    private function mentionedAirportCodes(array $result, ?array $primary, array $catalogue, array $stop): array
    {
        $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
        if ($text === '') {
            return [];
        }

        $seen = [];
        if ($primary !== null && $this->mentionsAirport($text, $primary['iata'], $primary['name'], $primary['city'] ?? null)) {
            $seen[$primary['iata']] = true;
        }

        if (preg_match_all('/\b[A-Z]{3}\b/', $text, $matches)) {
            foreach (array_unique($matches[0]) as $code) {
                if (isset($stop[$code]) || ! isset($catalogue[$code])) {
                    continue;
                }
                $seen[$code] = true;
            }
        }

        return array_keys($seen);
    }

    private function mentionsAirport(string $text, string $iata, string $name, ?string $city): bool
    {
        if ($iata !== '' && preg_match('/\b'.preg_quote($iata, '/').'\b/i', $text)) {
            return true;
        }

        $normalizedName = AirportNameNormalizer::normalize($name);
        if ($normalizedName !== '' && stripos($text, $normalizedName) !== false) {
            return true;
        }

        $generic = ['airport', 'international', 'regional', 'national', 'municipal', 'main', 'the', 'of', 'and', 'de', 'del', 'la', 'le', 'du', 'des', 'da', 'do', 'van', 'am', 'an', 'in', 'at', 'by', 'for'];
        $cityTokens = $city !== null
            ? array_filter(preg_split('/[^a-z0-9]+/', strtolower(AirportNameNormalizer::normalize($city))) ?: [], fn ($t) => strlen($t) >= 4)
            : [];
        if ($cityTokens !== []) {
            foreach ($cityTokens as $token) {
                if (stripos($text, $token) !== false) {
                    return true;
                }
            }
        }

        foreach (preg_split('/[^a-z0-9]+/', strtolower($normalizedName)) ?: [] as $token) {
            if (strlen($token) >= 4 && ! in_array($token, $generic, true) && ! in_array($token, $cityTokens, true) && stripos($text, $token) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, array{iata: string, name: string, source_count: int, source_row_count: int, probe_source_count: int, probe_source_row_count: int}>  $support
     * @param  array<string, array{name: string, city: ?string, countryCode: ?string}>  $catalogue
     * @return list<array{iata: string, name: string, source_count: int, source_row_count: int, probe_source_count: int, probe_source_row_count: int, same_country: bool, is_primary_supported: bool, is_probe_only: bool}>
     */
    private function formatAffectedAirports(array $support, ?string $targetCountryCode, array $catalogue): array
    {
        $out = [];
        foreach ($support as $code => $item) {
            $countryCode = $catalogue[$code]['countryCode'] ?? null;
            $isPrimarySupported = $item['source_count'] > 0;
            $isProbeOnly = $item['source_count'] === 0 && $item['probe_source_count'] > 0;
            $out[] = [
                'iata' => $item['iata'],
                'name' => $item['name'],
                'source_count' => $item['source_count'],
                'source_row_count' => $item['source_row_count'],
                'probe_source_count' => $item['probe_source_count'],
                'probe_source_row_count' => $item['probe_source_row_count'],
                'same_country' => $targetCountryCode === null ? false : $countryCode === $targetCountryCode,
                'is_primary_supported' => $isPrimarySupported,
                'is_probe_only' => $isProbeOnly,
            ];
        }

        usort($out, function ($a, $b) {
            $aScore = $a['source_count'] * 10 + $a['probe_source_count'];
            $bScore = $b['source_count'] * 10 + $b['probe_source_count'];
            if ($aScore !== $bScore) {
                return $bScore <=> $aScore;
            }
            if ($a['source_row_count'] !== $b['source_row_count']) {
                return $b['source_row_count'] <=> $a['source_row_count'];
            }

            return $a['iata'] <=> $b['iata'];
        });

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $primaryResults
     * @param  list<array<string, mixed>>  $probeResults
     * @return list<string>
     */
    private function scopeSignals(array $primaryResults, array $probeResults, ?string $countryName): array
    {
        $text = $this->combinedText($primaryResults).' '.$this->combinedText($probeResults);
        if (trim($text) === '') {
            return [];
        }

        $patterns = [
            'nationwide' => '/\bnation[-\s]?wide\b/i',
            'country-wide' => '/\bcountry[-\s]?wide\b/i',
            'across the country' => '/\bacross the country\b/i',
            'all airports' => '/\ball airports\b/i',
            'multiple airports' => '/\bmultiple airports\b/i',
            'several airports' => '/\bseveral airports\b/i',
            'airspace' => '/\bairspace\b/i',
        ];

        if ($countryName !== null && $countryName !== '') {
            $escaped = preg_quote($countryName, '/');
            $patterns["{$countryName} airports"] = "/\b{$escaped}(?:'s)?\s+airports\b/i";
            $patterns["airports across {$countryName}"] = "/\bairports\s+across\s+{$escaped}\b/i";
        }

        $found = [];
        foreach ($patterns as $label => $regex) {
            if (preg_match($regex, $text)) {
                $found[] = $label;
            }
        }

        return $found;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function combinedText(array $results): string
    {
        return implode(' ', array_map(fn ($r) => trim(($r['title'] ?? '').' '.($r['snippet'] ?? '')), $results));
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @param  list<array<string, mixed>>  $probeResults
     * @param  list<string>  $sameCountryCodes
     * @param  list<array<string, mixed>>  $affectedAirports
     * @param  array{earliest: ?string, latest: ?string}  $sourceDates
     * @return array<string, mixed>
     */
    private function scopeSuggestion(
        SearchIntent $intent,
        ?array $primary,
        array $results,
        array $probeResults,
        bool $probeSearched,
        array $scopeSignals,
        array $sameCountryCodes,
        array $affectedAirports,
        array $sourceDates,
    ): array {
        $primaryIata = $primary['iata'] ?? null;
        $sourcesExist = $results !== [] || $probeResults !== [];
        $nationalSignals = array_values(array_intersect(
            $scopeSignals,
            ['nationwide', 'country-wide', 'across the country', 'all airports']
        ));

        $wholeCountry = $sourcesExist && (
            ($nationalSignals !== [] && ($primary !== null || $intent->isCountryOnly()))
            || ($intent->isCountryOnly() && ($scopeSignals !== [] || count($sameCountryCodes) >= 2))
        );

        $scope = 'airport';
        $airports = [];
        $rationale = '';

        if ($wholeCountry) {
            $scope = 'country';
            $airports = $sameCountryCodes;
            $rationale = 'Source wording points beyond a single airport'.($scopeSignals !== [] ? ' ('.implode(', ', $scopeSignals).')' : '').'.';
        } elseif ($intent->isCountryOnly()) {
            if (count($sameCountryCodes) >= 2) {
                $scope = 'multiple_airports';
                $airports = $sameCountryCodes;
                $rationale = 'Sources mention several airports in the country: '.implode(', ', $sameCountryCodes).'.';
            } elseif (count($sameCountryCodes) === 1) {
                $scope = 'airport';
                $airports = $sameCountryCodes;
                $rationale = "Only one airport in the country has source support ({$sameCountryCodes[0]}); a narrower scope avoids over-broad country coverage.";
            } elseif ($sourcesExist) {
                $scope = 'country';
                $rationale = 'Sources discuss the country but do not identify specific airports; verify scope before relying on this.';
            } else {
                $scope = 'country';
                $rationale = 'No matching sources were found; this is a placeholder suggestion, not evidence.';
            }
        } elseif ($primaryIata !== null) {
            $others = array_values(array_filter($sameCountryCodes, fn ($code) => $code !== $primaryIata));
            if ($others !== []) {
                $scope = 'multiple_airports';
                $airports = array_values(array_unique(array_merge([$primaryIata], $others)));
                $rationale = 'Sources mention other airports in the same country: '.implode(', ', $others).'.';
            } else {
                $scope = 'airport';
                $airports = [$primaryIata];
                $rationale = $sourcesExist
                    ? "Only {$primaryIata} has primary source support in the results found."
                    : 'No matching sources were found; this is a placeholder suggestion, not evidence.';
            }
        }

        $dateFrom = $intent->dateFrom;
        $dateTo = $intent->dateTo;
        $datesFromSources = false;
        $dateMismatchWarning = null;

        if ($dateFrom === null && $sourceDates['earliest'] !== null) {
            $dateFrom = $sourceDates['earliest'];
            $dateTo = $sourceDates['latest'];
            $datesFromSources = true;
            // Emit a warning if the source publication dates are a significant
            // departure from what a human might expect (more than 7 days off).
            // This helps catch cases where sources mention a different event.
            if ($sourceDates['earliest'] !== null) {
                $daysDiffFromCurrent = abs(Carbon::parse($sourceDates['earliest'])->diffInDays(Carbon::now()));
                if ($daysDiffFromCurrent > 7) {
                    $dateMismatchWarning = "Source publication dates ({$sourceDates['earliest']}) differ significantly from the current date. Verify these represent the event date, not a follow-up report.";
                }
            }
        }

        // Check if source dates mismatch with the query date (when user provided one)
        if ($intent->dateFrom !== null && $sourceDates['earliest'] !== null) {
            $sourceEarliest = Carbon::parse($sourceDates['earliest']);
            $queryDate = Carbon::parse($intent->dateFrom);
            $daysDiffFromQuery = abs($sourceEarliest->diffInDays($queryDate));
            if ($daysDiffFromQuery > 0) {
                $dateMismatchWarning = "Source publication dates ({$sourceDates['earliest']}) differ from the queried date. Verify these in the linked sources before approving.";
            }
        }

        return [
            'scope' => $scope,
            'label' => match ($scope) {
                'country' => 'Whole country'.($intent->countryName ? " — {$intent->countryName}" : ''),
                'multiple_airports' => 'Multiple airports — '.implode(', ', $airports),
                default => 'Single airport'.($airports !== [] ? ' — '.implode(', ', $airports) : ''),
            },
            'airports' => array_values($airports),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'dates_from_sources' => $datesFromSources,
            'date_mismatch_warning' => $dateMismatchWarning,
            'rationale' => $rationale,
            'advisory' => true,
            'requires_human_approval' => true,
            'probe_considered' => $probeSearched,
        ];
    }

    /**
     * Confidence is computed from dated story groups only (each group counts
     * once), not from duplicate/syndicated copies. Undated groups/rows never
     * contribute; with no dated groups the level is capped at low.
     *
     * @param  array<string, int>  $datedByTierGroups
     * @return array{level: string, explanation: string}
     */
    private function confidence(array $datedByTierGroups, int $datedGroupCount, int $undatedCount): array
    {
        if ($datedGroupCount === 0) {
            if ($undatedCount === 0) {
                return [
                    'level' => 'none',
                    'explanation' => 'No matching sources were found — this is a coverage gap, not proof that nothing happened.',
                ];
            }

            return [
                'level' => 'low',
                'explanation' => "Only {$undatedCount} source(s) without a publication date were found — confidence is capped at low because no dated source confirms the event.",
            ];
        }

        $undatedNote = $undatedCount > 0
            ? " {$undatedCount} source(s) without a publication date are not counted."
            : '';

        $official = $datedByTierGroups['Official'] ?? 0;
        $reliable = ($datedByTierGroups['Reputable'] ?? 0) + ($datedByTierGroups['Local news'] ?? 0);
        $unverified = $datedByTierGroups['Unverified'] ?? 0;

        if ($official > 0) {
            return [
                'level' => 'high',
                'explanation' => "At least one official source was found ({$official} Official, {$reliable} Reputable/Local, {$unverified} Unverified lead(s)); duplicate copies are not counted twice.".$undatedNote,
            ];
        }
        if ($reliable > 0) {
            return [
                'level' => 'medium',
                'explanation' => "No official source was found; trust rests on {$reliable} Reputable/Local source(s) and {$unverified} Unverified lead(s); duplicate copies are not counted twice.".$undatedNote,
            ];
        }

        return [
            'level' => 'low',
            'explanation' => "Only {$unverified} unverified lead(s) were found — treat them as leads, not verified evidence; duplicate copies are not counted twice.".$undatedNote,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, int>  $byTierGroups
     * @param  list<array<string, mixed>>  $localEvents
     * @param  list<array<string, mixed>>  $probeResults
     * @param  array<string, string>  $engineErrors
     * @param  list<string>  $sourceDates
     * @return list<string>
     */
    private function gaps(
        SearchIntent $intent,
        array $results,
        array $byTierGroups,
        array $localEvents,
        bool $probeSearched,
        array $probeResults,
        array $engineErrors,
        array $sourceDates,
        int $groupCount,
        int $missingDateCount = 0,
        int $undatedCount = 0,
        int $displayOnlyCount = 0,
    ): array {
        $gaps = [];

        if ($intent->dateFrom === null) {
            $gaps[] = 'No date was given in the question — coverage may include unrelated dates.';
        }
        if ($results === [] && $undatedCount === 0) {
            $gaps[] = 'No matching sources were found in the live engines; treat this as a coverage gap, not proof that nothing happened.';
        }
        if ($results !== [] && ($byTierGroups['Unverified'] ?? 0) === $groupCount) {
            $gaps[] = 'Only unverified leads were found — no official, reputable or local-news source confirmed the event.';
        } elseif ($results !== [] && ($byTierGroups['Official'] ?? 0) === 0) {
            $gaps[] = 'No official source was found; reliance is on reputable/local reporting and unverified leads.';
        }
        if ($probeSearched && $probeResults === []) {
            $gaps[] = 'The country-scope probe found no additional airports or nationwide source.';
        }
        if (($results !== [] || $undatedCount > 0) && $sourceDates === []) {
            $gaps[] = 'Sources found carry no usable publication date; event dates cannot be confirmed from them.';
        }
        if ($intent->dateFrom !== null && $sourceDates !== [] && $missingDateCount > 0) {
            $gaps[] = "{$missingDateCount} source(s) carry no publication date; they cannot confirm the searched date.";
        }
        if ($intent->dateFrom === null && $results !== [] && $sourceDates !== []) {
            $gaps[] = 'Suggested dates use source publication dates because no event dates were given — confirm before saving.';
        }
        if ($localEvents === []) {
            $gaps[] = 'No matching record in the local EoC database.';
        } elseif (array_filter($localEvents, fn ($e) => ($e['grade'] ?? '') !== 'unverified_lead') === []) {
            $gaps[] = 'The local EoC database has only unverified lead(s) for this search.';
        }
        if ($engineErrors !== []) {
            $gaps[] = 'Some engines could not be searched: '.implode(', ', array_keys($engineErrors)).'.';
        }

        if ($displayOnlyCount > 0) {
            $gaps[] = DisplayOnlySources::BraveLimitation;
        }

        return $gaps;
    }
}
