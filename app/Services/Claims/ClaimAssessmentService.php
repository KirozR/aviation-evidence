<?php

namespace App\Services\Claims;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Country;
use App\Models\EocEvent;
use App\Services\EoC\EoCEngine;

class ClaimAssessmentService
{
    private EoCEngine $eocEngine;

    public function __construct(EoCEngine $eocEngine)
    {
        $this->eocEngine = $eocEngine;
    }

    /**
     * Assess a single claim: evaluate each leg against EOC events.
     */
    public function assess(Claim $claim): array
    {
        $legs = $claim->legs()->get();
        $legData = [];
        $helpersPerLeg = [];

        foreach ($legs as $leg) {
            $legData[] = [
                'dep_airport' => $leg->dep_airport,
                'arr_airport' => $leg->arr_airport,
                'dep_date' => $leg->dep_date->format('Y-m-d'),
                'dep_time' => $leg->dep_time,
                'arr_time' => $leg->arr_time,
            ];

            // Look up EOC events for this leg's airports + airline + date
            $airlineCode = null;
            if (preg_match('/^([A-Za-z]{2})/', trim((string) $leg->flight_number), $matches)) {
                $airlineCode = strtoupper($matches[1]);
            }
            $depEvent = $this->findEocEvent($leg->dep_airport, $leg->dep_date->format('Y-m-d'), $airlineCode);
            $arrEvent = $this->findEocEvent($leg->arr_airport, $leg->dep_date->format('Y-m-d'), $airlineCode);

            $helpersPerLeg[] = [
                'ab4' => $depEvent?->description ?? '',
                'ab6' => $arrEvent?->description ?? '',
                'ac4' => $depEvent ? 'reject' : '',
                'ac6' => $arrEvent ? 'reject' : '',
            ];

            // Store per-leg EOC event links for BOTH airports.
            $leg->update([
                'eoc_event_id' => $depEvent?->id,
                'arr_eoc_event_id' => $arrEvent?->id,
            ]);
        }

        $result = $this->eocEngine->evaluateBooking($legData, $helpersPerLeg);

        // Update each leg with EOC results
        foreach ($legs as $i => $leg) {
            $legResult = $result['leg_results'][$i] ?? [];
            $leg->update([
                'eoc_status' => $legResult['status'] ?? null,
                'eoc_message' => $legResult['message'] ?? null,
            ]);
        }

        // Update claim with booking-level result
        $claim->update([
            'eoc_status' => $result['booking_status'],
            'eoc_recommendation' => $result['recommendation'],
            'assessed_at' => now(),
            'assessed_by' => auth()->id(),
        ]);

        return $result;
    }

    /**
     * Find an EOC event affecting a leg on a given date. Matches, in
     * priority order: evidence strength (verified official first),
     * the airport itself, the operating airline, airports listed in the
     * event's affected_airports, the airport's country, and global
     * events. Court decisions and unverified leads never match.
     */
    private function findEocEvent(string $iataCode, string $date, ?string $airlineCode = null): ?EocEvent
    {
        $airport = Airport::where('iata_code', strtoupper($iataCode))->first();
        $airline = $airlineCode ? Airline::where('iata_code', $airlineCode)->first() : null;

        if (! $airport && ! $airline) {
            return null;
        }

        $airportId = (int) ($airport?->id ?? 0);
        $airlineId = (int) ($airline?->id ?? 0);

        // Unverified leads never drive a reject recommendation on their
        // own: only curated official/reputable records match.
        return EocEvent::where('event_type', '!=', 'court_decision')
            ->where('grade', '!=', 'unverified_lead')
            ->whereRaw('DATE(start_date) <= ?', [$date])
            ->where(function ($q) use ($date) {
                $q->whereNull('end_date')
                    ->orWhereRaw('DATE(end_date) >= ?', [$date]);
            })
            ->where(function ($q) use ($airport, $airline, $iataCode) {
                if ($airport) {
                    $q->orWhere('airport_id', $airport->id);
                    if ($airport->country_id) {
                        $q->orWhere('country_id', $airport->country_id);
                    }
                }
                if ($airline) {
                    $q->orWhere('airline_id', $airline->id);
                }
                $q->orWhere('scope', 'global')
                    ->orWhere('affected_airports', 'like', '%"'.strtoupper($iataCode).'"%');
            })
            // Strongest evidence first: verified official, verified
            // reputable, unverified official, unverified reputable.
            ->orderByRaw("CASE WHEN grade = 'official_record' AND is_verified = 1 THEN 0 WHEN grade = 'reputable_reporting' AND is_verified = 1 THEN 1 WHEN grade = 'official_record' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE WHEN airport_id = {$airportId} AND {$airportId} > 0 THEN 0 WHEN airline_id = {$airlineId} AND {$airlineId} > 0 THEN 1 ELSE 2 END")
            ->orderByDesc('start_date')
            ->first();
    }

    /**
     * Override EOC recommendation manually (audit-logged).
     */
    public function override(Claim $claim, string $newRecommendation, string $reason): void
    {
        $old = $claim->eoc_recommendation;

        $claim->update([
            'eoc_recommendation' => $newRecommendation,
            'assessor_notes' => ($claim->assessor_notes ?? '')."\n[Override] {$old} → {$newRecommendation}: {$reason}",
            'assessed_at' => now(),
            'assessed_by' => auth()->id(),
        ]);

        AuditLog::record('override_recommendation', 'Claim', $claim->id, [
            'old' => $old,
            'new' => $newRecommendation,
            'reason' => $reason,
        ]);
    }
}
