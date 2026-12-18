<?php

namespace App\Services\EoC;

class EoCEngine
{
    /**
     * Evaluate EoC status for a given leg.
     *
     * @param array $leg  Keys: dep_airport, arr_airport, dep_date, dep_time, arr_time, reason
     * @param array $helpers  Keys: ab4 (dep airport name), ab6 (arr airport name), ac4 (dep reject flag), ac6 (arr reject flag)
     * @return array ['status' => 'eoc_confirmed'|'no_eoc'|'insufficient_evidence', 'message' => string, 'affected_leg' => ?string]
     */
    public function evaluateLeg(array $leg, array $helpers): array
    {
        $depAirport = $leg['dep_airport'] ?? '';
        $arrAirport = $leg['arr_airport'] ?? '';

        $depReject = ($helpers['ac4'] ?? '') === 'reject';
        $arrReject = ($helpers['ac6'] ?? '') === 'reject';

        // Report both airports when both have an EoC event; a single
        // airline/country-wide event matching both sides is reported once.
        $parts = [];
        if ($depReject) {
            $parts[] = "Reject Because {$depAirport} airport had an EoC: " . ($helpers['ab4'] ?? '');
        }
        if ($arrReject && ! ($depReject && ($helpers['ab6'] ?? '') === ($helpers['ab4'] ?? ''))) {
            $parts[] = "Reject Because {$arrAirport} airport had an EoC: " . ($helpers['ab6'] ?? '');
        }

        if ($parts !== []) {
            return [
                'status'  => 'eoc_confirmed',
                'message' => implode('; ', $parts),
                'affected_leg' => $depReject && $arrReject ? 'both' : ($depReject ? 'departure' : 'arrival'),
            ];
        }

        return [
            'status'  => 'no_eoc',
            'message' => 'No Extra Ordinary Circumstances',
            'affected_leg' => null,
        ];
    }

    /**
     * Evaluate a full booking (1-3 legs).
     *
     * @param array $legs  Array of leg arrays
     * @param array $helpersPerLeg  Array of helper arrays, one per leg
     * @return array ['booking_status' => string, 'leg_results' => array, 'recommendation' => string]
     */
    public function evaluateBooking(array $legs, array $helpersPerLeg): array
    {
        $legResults = [];
        $anyEoc = false;
        $affectedLegs = [];

        foreach ($legs as $i => $leg) {
            $helpers = $helpersPerLeg[$i] ?? [];
            $result = $this->evaluateLeg($leg, $helpers);
            $legResults[] = $result;

            if ($result['status'] === 'eoc_confirmed') {
                $anyEoc = true;
                $affectedLegs[] = $i + 1;
            }
        }

        $bookingStatus = $anyEoc ? 'eoc_confirmed' : 'no_eoc';

        $recommendation = match ($bookingStatus) {
            'eoc_confirmed' => 'Recommend Closure',
            'no_eoc'        => 'Pursue',
            default         => 'Hold for Review',
        };

        return [
            'booking_status'   => $bookingStatus,
            'leg_results'      => $legResults,
            'affected_legs'    => $affectedLegs,
            'recommendation'   => $recommendation,
        ];
    }
}
