<?php

namespace App\Services\Claims;

use App\Models\Claim;
use App\Services\Research\KumoTabularService;
use App\Services\Research\NvidiaResearcher;
use App\Services\Research\PerplexityDecider;
use App\Services\Research\SafetyGuardService;

/**
 * AI assistance for claim handlers.
 *
 * Two independent helpers:
 *  - triage():   Perplexity Decider classifies the disruption cause and
 *                estimates airline attribution and evidence strength.
 *  - research(): NVIDIA NIM chat model finds cited news/official sources
 *                about the disruption.
 *
 * Both are advisory only. A human assessor remains responsible for every
 * decision. Only claim/leg text is sent — never booking references, passenger
 * data or attachment contents. Safety Guard flags are advisory too: flagged
 * results are kept with a warning note, not blocked or discarded.
 */
class ClaimAiAssistant
{
    private ?SafetyGuardService $safetyGuard;

    private ?KumoTabularService $kumo;

    public function __construct(
        private PerplexityDecider $decider,
        private NvidiaResearcher $researcher,
        ?SafetyGuardService $safetyGuard = null,
        ?KumoTabularService $kumo = null,
    ) {
        $this->safetyGuard = $safetyGuard;
        $this->kumo = $kumo;
    }

    /**
     * Advisory Kumo Tabular outcome prediction (fail-open).
     *
     * @return array<string, mixed>
     */
    private function kumoOutcome(Claim $claim): array
    {
        $service = $this->kumo ?? app(KumoTabularService::class);

        try {
            return $service->predictClaimOutcome($claim);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'prediction' => null, 'probabilities' => null, 'context_size' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Safety Guard screen (fail-open): returns verdict array; on any guard
     * error the caller proceeds and the verdict records the error.
     *
     * Flagged ("unsafe") content is never discarded: triage/research still
     * run and their results are kept, with a {@see guardWarning()} note
     * attached so handlers know to verify before relying on them. Keeping
     * the results matters for learning — EoC/research capture must not lose
     * evidence just because a guard disagrees with its wording.
     *
     * @return array{status: string, user_safety: string|null, response_safety: string|null, categories: array<string>, error: string|null}
     */
    private function guard(string $userText, ?string $assistantText = null): array
    {
        $service = $this->safetyGuard ?? app(SafetyGuardService::class);

        try {
            return $service->classify($userText, $assistantText);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'user_safety' => null, 'response_safety' => null, 'categories' => [], 'error' => $e->getMessage()];
        }
    }

    private function guardFlagged(array $verdict): bool
    {
        return ($verdict['user_safety'] ?? null) === 'unsafe'
            || ($verdict['response_safety'] ?? null) === 'unsafe';
    }

    /**
     * Small caution note shown next to flagged-but-kept results, or null
     * when the guard did not flag the content.
     */
    private function guardWarning(array $verdict, string $subject): ?string
    {
        if (! $this->guardFlagged($verdict)) {
            return null;
        }

        $categories = implode(', ', $verdict['categories'] ?: ['unsafe content']);

        return "Safety Guard flagged {$subject} ({$categories}). Results are kept for internal review and learning — please verify before relying on or sharing them.";
    }

    /**
     * Structured triage of the claim's disruption cause.
     *
     * @return array<string, mixed>
     */
    public function triage(Claim $claim): array
    {
        $claim->loadMissing(['legs.eocEvent', 'legs.arrEocEvent']);

        $questions = [
            'event_category' => [
                'type' => 'choice',
                'instructions' => 'Which category best explains the disruption described in this flight claim?',
                'criteria' => [
                    'technical' => 'Aircraft technical fault, maintenance issue, or defect',
                    'weather' => 'Weather conditions such as storm, snow, fog, or hurricane',
                    'strike' => 'Industrial action by airline, airport, or ATC staff',
                    'atc' => 'Air traffic control restriction, slot limit, or airspace closure',
                    'security' => 'Security incident, drone, evacuation, or police action',
                    'other' => 'A different cause not listed above',
                ],
            ],
            'airline_attributable' => [
                'type' => 'noul',
                'instructions' => 'Is the disruption likely attributable to the airline rather than an extraordinary circumstance?',
                'criteria' => [
                    'true' => 'The cause described is internal to the airline: technical fault, crew, operations, or overbooking.',
                    'false' => 'The cause described is external or extraordinary: weather, ATC, strike, or security.',
                ],
            ],
            'evidence_strength' => [
                'type' => 'score',
                'instructions' => 'How complete is the evidence available for this claim?',
                'criteria' => [
                    'No documentary evidence and no linked disruption record',
                    'Some documentation, but cause or impact is unclear',
                    'Clear documentation of the disruption, but cause attribution is incomplete',
                    'Clear documentation and a linked disruption record or source',
                ],
            ],
        ];

        $stateText = $this->stateText($claim);
        $safety = $this->guard($stateText);
        $safetyWarning = $this->guardWarning($safety, 'this claim summary');

        $result = $this->decider->decide($stateText, $questions);

        if ($result['error'] !== null) {
            return [
                'answers' => [],
                'suggestion' => null,
                'category' => null,
                'model' => null,
                'usage' => null,
                'safety' => $safety,
                'safety_warning' => $safetyWarning,
                'error' => $result['error'],
            ];
        }

        $answers = $result['answers'];
        $attributable = (float) ($answers['airline_attributable']['noul'] ?? 0);
        $evidence = (float) ($answers['evidence_strength']['score'] ?? 0);

        return [
            'answers' => $answers,
            'suggestion' => $this->suggest($attributable, $evidence),
            'category' => $answers['event_category']['choice'] ?? null,
            'model' => $result['model'],
            'usage' => $result['usage'],
            'safety' => $safety,
            'safety_warning' => $safetyWarning,
            'kumo' => $this->kumoOutcome($claim),
            'error' => null,
        ];
    }

    /**
     * Find cited public sources about the disruption.
     *
     * @return array<string, mixed>
     */
    public function research(Claim $claim): array
    {
        $claim->loadMissing('legs');

        $query = $this->researchQuery($claim);
        $safety = $this->guard($query);
        $warnings = array_filter([$this->guardWarning($safety, 'the research query')]);

        $result = $this->researcher->research($query);

        // Screen the generated research text as the assistant response.
        // Flagged output is kept with a warning, never discarded: handlers
        // still need the sources to check EoC events and learn from them.
        $responseText = trim(implode("\n", array_map(
            fn ($r) => trim((string) ($r['content'] ?? $r['snippet'] ?? '')),
            $result['results'] ?? []
        )));
        if ($responseText !== '') {
            $responseSafety = $this->guard($query, $responseText);
            $safety['response_safety'] = $responseSafety['response_safety'];
            $safety['status'] = $responseSafety['status'];
            $safety['error'] = $responseSafety['error'];
            $outputWarning = $this->guardWarning($responseSafety, 'the generated research output');
            if ($outputWarning !== null) {
                $warnings[] = $outputWarning;
            }
        }

        return [
            'query' => $query,
            'results' => $result['results'],
            'model' => $result['model'],
            'safety' => $safety,
            'safety_warning' => $warnings !== [] ? implode(' ', $warnings) : null,
            'error' => $result['error'],
        ];
    }

    /**
     * Claim text handed to the decision model. Deliberately excludes booking
     * references, passenger details and attachment contents.
     */
    private function stateText(Claim $claim): string
    {
        $lines = [
            'Claim '.$claim->internal_id.' under '.$claim->jurisdiction.' for '.$claim->claim_type.'.',
        ];

        foreach ($claim->legs as $leg) {
            $line = sprintf(
                'Leg %d: flight %s%s from %s to %s on %s',
                $leg->leg_order,
                $leg->flight_number,
                $leg->airline_name ? ' ('.$leg->airline_name.')' : '',
                $leg->dep_airport,
                $leg->arr_airport,
                $leg->dep_date?->format('Y-m-d') ?? 'unknown date'
            );
            if ($leg->delay_minutes !== null) {
                $line .= ', delay '.$leg->delay_minutes.' minutes';
            }
            $linked = [];
            if ($leg->eocEvent) {
                $linked[] = $leg->dep_airport.' departure: '.$leg->eocEvent->description;
            }
            if ($leg->arrEocEvent) {
                $linked[] = $leg->arr_airport.' arrival: '.$leg->arrEocEvent->description;
            }
            $line .= $linked !== []
                ? ', linked disruption record(s): '.implode('; ', $linked)
                : ', no linked disruption record';
            $lines[] = $line.'.';
        }

        if ($claim->refusal_reason) {
            $lines[] = 'Airline refusal reason: '.$claim->refusal_reason;
        }

        if ($claim->assessor_notes) {
            $lines[] = 'Assessor notes: '.$claim->assessor_notes;
        }

        return implode("\n", $lines);
    }

    private function researchQuery(Claim $claim): string
    {
        $leg = $claim->legs->first();
        $parts = ['Find verifiable news or official sources about a flight disruption.'];

        if ($leg) {
            $parts[] = 'Flight '.$leg->flight_number
                .($leg->airline_name ? ' operated by '.$leg->airline_name : '')
                .' route '.$leg->dep_airport.' to '.$leg->arr_airport
                .' on '.$leg->dep_date?->format('Y-m-d').'.';
        }

        $parts[] = 'Claim type: '.$claim->claim_type.'.';

        if ($claim->refusal_reason) {
            $parts[] = 'Airline stated reason: '.$claim->refusal_reason.'.';
        }

        $parts[] = 'Look for strikes, air traffic control restrictions, weather closures, technical faults, or airport disruptions within two days of that date and location. Include source URLs.';

        return implode(' ', $parts);
    }

    /**
     * Structured findings summary for the claim page: what the EoC checker
     * linked for each departure/arrival airport, plus the Perplexity
     * triage scores. Deterministic — composed from stored results only,
     * no extra AI call.
     *
     * @return array<string, mixed>
     */
    public function findingsReport(Claim $claim): array
    {
        $claim->loadMissing(['legs.eocEvent', 'legs.arrEocEvent']);

        $summariseEvent = function ($event): ?array {
            if (! $event) {
                return null;
            }

            return [
                'description' => $event->description,
                'type' => $event->event_type,
                'grade' => $event->grade,
                'source_name' => $event->source_name,
                'source_url' => $event->source_url,
                'start_date' => $event->start_date?->format('Y-m-d'),
                'end_date' => $event->end_date?->format('Y-m-d'),
            ];
        };

        $airports = [];
        foreach ($claim->legs as $leg) {
            $airports[] = [
                'leg_order' => $leg->leg_order,
                'dep_code' => $leg->dep_airport,
                'dep_event' => $summariseEvent($leg->eocEvent),
                'arr_code' => $leg->arr_airport,
                'arr_event' => $summariseEvent($leg->arrEocEvent),
            ];
        }

        $triage = null;
        if ($claim->ai_triage) {
            $triage = [
                'category' => $claim->ai_triage['category'] ?? null,
                'attribution' => isset($claim->ai_triage['answers']['airline_attributable']['noul'])
                    ? (float) $claim->ai_triage['answers']['airline_attributable']['noul'] : null,
                'evidence' => isset($claim->ai_triage['answers']['evidence_strength']['score'])
                    ? (float) $claim->ai_triage['answers']['evidence_strength']['score'] : null,
                'suggestion' => $claim->ai_triage['suggestion'] ?? null,
            ];
        }

        $checker = null;
        if ($claim->eoc_status) {
            $checker = [
                'status' => $claim->eoc_status,
                'recommendation' => $claim->eoc_recommendation,
                'assessed_at' => $claim->assessed_at?->format('d/m/Y H:i'),
            ];
        }

        return [
            'airports' => $airports,
            'triage' => $triage,
            'checker' => $checker,
        ];
    }

    private function suggest(float $attributable, float $evidence): string
    {
        if ($attributable >= 0.7 && $evidence >= 2.0) {
            return 'Pursue — cause appears airline-attributable and evidence is reasonably strong.';
        }

        if ($attributable >= 0.7) {
            return 'Pursue — cause appears airline-attributable, but gather more evidence first.';
        }

        if ($attributable >= 0.4) {
            return 'Hold for review — cause attribution is unclear.';
        }

        return 'Likely extraordinary circumstances — consider closure, subject to human review.';
    }
}
