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

        // AC4 = departure airport reject flag (fixed from AC5)
        if (($helpers['ac4'] ?? '') === 'reject') {
            return [
                'status'  => 'eoc_confirmed',
                'message' => "Reject Because {$depAirport} airport had an EoC: " . ($helpers['ab4'] ?? ''),
                'affected_leg' => 'departure',
            ];
        }

        // AC6 = arrival airport reject flag
        if (($helpers['ac6'] ?? '') === 'reject') {
            return [
                'status'  => 'eoc_confirmed',
                'message' => "Reject Because {$arrAirport} airport had an EoC: " . ($helpers['ab6'] ?? ''),
                'affected_leg' => 'arrival',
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
