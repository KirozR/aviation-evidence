<?php

namespace App\Services\Evidence;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\EocEvent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EvidenceReportService
{
    /**
     * Generate a PDF evidence report for a claim.
     *
     * @return string Path to the generated PDF file
     */
    public function generate(Claim $claim): string
    {
        $claim->load(['legs.eocEvent', 'assignedAgent', 'assessor']);

        $data = [
            'claim'          => $claim,
            'generated_at'   => now()->format('Y-m-d H:i:s'),
            'generated_by'   => auth()->user()->name ?? 'System',
            'timeline'       => $this->buildTimeline($claim),
            'eoc_summary'    => $this->buildEocSummary($claim),
            'source_grades'  => $this->buildSourceGrades($claim),
            'impact_summary' => $this->buildImpactSummary($claim),
            'assessment'     => $this->buildAssessmentRationale($claim),
            'snapshot_hashes' => $this->buildSnapshotHashes($claim),
        ];

        $pdf = Pdf::loadView('reports.evidence', $data);
        $pdf->setPaper('A4', 'portrait');

        $filename = "evidence-report-{$claim->internal_id}-" . now()->format('Y-m-d-His') . ".pdf";
        $path = "reports/{$filename}";

        Storage::disk('local')->put($path, $pdf->output());

        \App\Models\AuditLog::record('export_evidence_report', 'Claim', $claim->id, [
            'filename' => $filename,
            'path'     => $path,
        ]);

        return $path;
    }

    /**
     * Build a chronological timeline of events for the claim.
     */
    private function buildTimeline(Claim $claim): array
    {
        $timeline = [];

        $timeline[] = [
            'date'        => $claim->created_at->format('Y-m-d H:i'),
            'event'       => 'Claim created',
            'details'     => "Internal ID: {$claim->internal_id}, Jurisdiction: {$claim->jurisdiction}",
            'source'      => 'System',
            'grade'       => null,
        ];

        foreach ($claim->legs as $leg) {
            if ($leg->eocEvent) {
                $event = $leg->eocEvent;
                $timeline[] = [
                    'date'        => $event->start_date->format('Y-m-d'),
                    'event'       => "EOC Event: {$event->event_type}",
                    'details'     => $event->description ?? 'No description',
                    'source'      => $event->source_name ?? 'Unknown',
                    'grade'       => $event->grade,
                    'url'         => $event->source_url,
                ];
            }

            if ($leg->eoc_status) {
                $timeline[] = [
                    'date'        => $claim->assessed_at?->format('Y-m-d H:i') ?? 'N/A',
                    'event'       => "Leg {$leg->leg_order} EoC: " . ($leg->eoc_status === 'eoc_confirmed' ? 'Confirmed' : 'Not confirmed'),
                    'details'     => $leg->eoc_message ?? '',
                    'source'      => 'EoC Engine v1',
                    'grade'       => null,
                ];
            }
        }

        if ($claim->assessed_at) {
            $timeline[] = [
                'date'        => $claim->assessed_at->format('Y-m-d H:i'),
                'event'       => 'Claim assessed',
                'details'     => "Status: {$claim->eoc_status}, Recommendation: {$claim->eoc_recommendation}",
                'source'      => 'EoC Engine v1',
                'grade'       => null,
            ];
        }

        if ($claim->status === 'escalated_to_lawyer') {
            $timeline[] = [
                'date'        => $claim->updated_at->format('Y-m-d H:i'),
                'event'       => 'Escalated to lawyer',
                'details'     => $claim->assessor_notes ?? '',
                'source'      => 'System',
                'grade'       => null,
            ];
        }

        // Sort by date
        usort($timeline, fn($a, $b) => strcmp($a['date'], $b['date']));

        return $timeline;
    }

    /**
     * Build EoC summary section.
     */
    private function buildEocSummary(Claim $claim): array
    {
        $summary = [
            'booking_status'   => $claim->eoc_status ?? 'Not assessed',
            'recommendation'   => $claim->eoc_recommendation ?? '—',
            'affected_legs'    => [],
            'legs'             => [],
        ];

        foreach ($claim->legs as $leg) {
            $summary['legs'][] = [
                'order'    => $leg->leg_order,
                'route'    => "{$leg->dep_airport} → {$leg->arr_airport}",
                'date'     => $leg->dep_date->format('Y-m-d'),
                'flight'   => $leg->flight_number,
                'status'   => $leg->eoc_status ?? 'Not assessed',
                'message'  => $leg->eoc_message ?? '—',
                'source'   => $leg->eocEvent?->source_name ?? '—',
                'grade'    => $leg->eocEvent?->grade ?? '—',
                'url'      => $leg->eocEvent?->source_url ?? null,
            ];

            if ($leg->eoc_status === 'eoc_confirmed') {
                $summary['affected_legs'][] = $leg->leg_order;
            }
        }

        return $summary;
    }

    /**
     * Build source grades section.
     */
    private function buildSourceGrades(Claim $claim): array
    {
        $sources = [];

        foreach ($claim->legs as $leg) {
            if ($leg->eocEvent) {
                $event = $leg->eocEvent;
                $sources[] = [
                    'name'   => $event->source_name ?? 'Unknown',
                    'url'    => $event->source_url ?? 'N/A',
                    'grade'  => $event->grade,
                    'grade_label' => match ($event->grade) {
                        'official_record'    => 'Official Record',
                        'reputable_reporting' => 'Reputable Reporting',
                        'unverified_lead'    => 'Unverified Lead',
                        default              => 'Unknown',
                    },
                    'event'  => $event->event_type,
                    'scope'  => $event->scope,
                ];
            }
        }

        // Deduplicate by URL
        $unique = [];
        $seen = [];
        foreach ($sources as $s) {
            if (!in_array($s['url'], $seen)) {
                $seen[] = $s['url'];
                $unique[] = $s;
            }
        }

        return $unique;
    }

    /**
     * Build impact summary section.
     */
    private function buildImpactSummary(Claim $claim): ?array
    {
        $airports = [];
        foreach ($claim->legs as $leg) {
            $airports[] = $leg->dep_airport;
            $airports[] = $leg->arr_airport;
        }
        $airports = array_unique($airports);

        $countries = [];
        foreach ($airports as $iata) {
            $airport = \App\Models\Airport::where('iata_code', $iata)->first();
            if ($airport && $airport->country) {
                $countries[] = $airport->country->name;
            }
        }

        return [
            'airports'  => $airports,
            'countries' => array_unique($countries),
            'scope'     => $claim->eoc_status === 'eoc_confirmed' ? 'EoC confirmed on affected leg(s)' : 'No EoC confirmed',
        ];
    }

    /**
     * Build assessment rationale section.
     */
    private function buildAssessmentRationale(Claim $claim): array
    {
        $rationale = [];

        if ($claim->eoc_status === 'eoc_confirmed') {
            $rationale[] = "Extraordinary circumstances confirmed on the following leg(s): " . implode(', ', array_map(fn($l) => "Leg {$l->leg_order} ({$l->dep_airport}→{$l->arr_airport})", $claim->legs->where('eoc_status', 'eoc_confirmed')->all()));
            $rationale[] = "Recommendation: {$claim->eoc_recommendation}.";
            $rationale[] = "The airline's refusal reason is supported by official/reputable evidence for the affected airport(s) on the scheduled date.";
        } elseif ($claim->eoc_status === 'no_eoc') {
            $rationale[] = "No extraordinary circumstances found for any leg of this booking.";
            $rationale[] = "Recommendation: {$claim->eoc_recommendation}.";
            $rationale[] = "The airline's refusal reason is not supported by available evidence.";
        } else {
            $rationale[] = "Claim has not been assessed yet.";
        }

        if ($claim->assessor_notes) {
            $rationale[] = "Assessor notes: " . $claim->assessor_notes;
        }

        return $rationale;
    }

    /**
     * Build snapshot hashes for integrity verification.
     */
    private function buildSnapshotHashes(Claim $claim): array
    {
        $hashes = [];

        foreach ($claim->legs as $leg) {
            if ($leg->eocEvent && $leg->eocEvent->source_url) {
                $hashes[] = [
                    'source' => $leg->eocEvent->source_name ?? 'Unknown',
                    'url'    => $leg->eocEvent->source_url,
                    'hash'   => hash('sha256', $leg->eocEvent->source_url . $leg->eocEvent->start_date),
                ];
            }
        }

        return $hashes;
    }

    /**
     * Download the generated PDF.
     */
    public function download(Claim $claim): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $path = $this->generate($claim);
        $fullPath = Storage::disk('local')->path($path);

        return response()->download($fullPath, basename($path), [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
