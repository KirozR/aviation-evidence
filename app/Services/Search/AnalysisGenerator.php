<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Models\CourtDecision;
use App\Services\Research\PerplexityDecider;

/**
 * Deterministic analysis of kept live sources plus the AI structured
 * analysis (PerplexityDecider): dates, affected airports/countries, scope
 * signals, matching court decisions and a suggested next step. Wording is
 * evidence-bound ("sources mention...") rather than asserting facts the
 * snippets do not support.
 */
class AnalysisGenerator
{
    public function __construct(
        protected PerplexityDecider $decider
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, mixed>>  $localEvents
     * @return array<string, mixed>
     */
    public function generate(
        array $results,
        array $localEvents,
        string $code,
        ?string $date,
        int $filteredOut = 0,
        ?string $countryName = null,
        bool $countryMode = false
    ): array {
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

        $hasCuratedEvent = collect($localEvents)->contains(
            fn ($e) => ($e['grade'] ?? 'reputable_reporting') !== 'unverified_lead'
        );

        if ($hasCuratedEvent) {
            $recommendation = 'A matching EoC event is already recorded in the local database (see below). A human assessor should decide the claim outcome; the system only recommends.';
        } elseif (! empty($localEvents)) {
            $recommendation = 'Only an unverified lead is recorded in the local database (see below) — review it before relying on it; a lead alone does not confirm extra ordinary circumstances.';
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
        $analysis = $this->decideAnalysis($combined, $code, $countryName, $countryMode);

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
     *
     * @return array<string, mixed>
     */
    private function decideAnalysis(string $combined, string $code, ?string $countryName, bool $countryMode): array
    {
        if (trim($combined) === '') {
            return [
                'status' => 'skipped',
                'error' => 'No source text to analyse.',
            ];
        }

        if (! (bool) config('services.live_search.ai_analysis', false)) {
            return [
                'status' => 'skipped',
                'error' => 'AI analysis disabled.',
            ];
        }

        if (! (bool) config('services.nvidia_ai_enabled', true)) {
            return [
                'status' => 'skipped',
                'error' => 'Hosted AI is disabled.',
            ];
        }

        $questions = [];
        if ($code !== '' || $countryMode) {
            $questions['disruption_cause'] = [
                'type' => 'choice',
                'instructions' => "Identify the primary cause of disruption for {$this->targetName($code, $countryName, $countryMode)}. Choose one of the listed causes.",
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

        if (($decision['error'] ?? null) !== null) {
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
            return "the {$countryName} region";
        }

        if ($code !== '') {
            $airport = Airport::where('iata_code', $code)->first();
            if ($airport) {
                return "{$airport->name} ({$code})";
            }
        }

        return $code !== '' ? "airport {$code}" : 'this location';
    }
}
