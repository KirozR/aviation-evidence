<?php

namespace App\Services\Claims;

use App\Models\Claim;
use App\Models\EocEvent;
use App\Models\ClaimLeg;
use App\Models\Airport;
use App\Models\Country;

class RetroMatchingService
{
    /**
     * Find all open claims affected by a new/updated EOC event.
     *
     * @return array of ['claim' => Claim, 'matching_legs' => array, 'match_reason' => string]
     */
    public function findAffectedClaims(EocEvent $event): array
    {
        $affected = [];

        // Get all non-closed claims
        $claims = Claim::whereNotIn('status', ['closed'])->with('legs')->get();

        foreach ($claims as $claim) {
            $matchingLegs = [];

            foreach ($claim->legs as $leg) {
                if ($this->legMatchesEvent($leg, $event)) {
                    $matchingLegs[] = $leg;
                }
            }

            if (!empty($matchingLegs)) {
                $affected[] = [
                    'claim'         => $claim,
                    'matching_legs' => $matchingLegs,
                    'match_reason'  => $this->buildMatchReason($event, $matchingLegs),
                ];
            }
        }

        return $affected;
    }

    /**
     * Check if a claim leg matches an EOC event.
     */
    private function legMatchesEvent(ClaimLeg $leg, EocEvent $event): bool
    {
        $legDate = $leg->dep_date->format('Y-m-d');

        // Date range check
        if ($legDate < $event->start_date->format('Y-m-d')) {
            return false;
        }
        if ($event->end_date && $legDate > $event->end_date->format('Y-m-d')) {
            return false;
        }

        // Airport-level match
        if ($event->airport_id) {
            $airport = Airport::find($event->airport_id);
            if ($airport && ($leg->dep_airport === $airport->iata_code || $leg->arr_airport === $airport->iata_code)) {
                return true;
            }
        }

        // Country-level match (countrywide event)
        if ($event->country_id && $event->scope === 'country') {
            $country = Country::find($event->country_id);
            if ($country) {
                $depAirport = Airport::where('iata_code', $leg->dep_airport)->first();
                $arrAirport = Airport::where('iata_code', $leg->arr_airport)->first();

                if (($depAirport && $depAirport->country_id === $country->id) ||
                    ($arrAirport && $arrAirport->country_id === $country->id)) {
                    return true;
                }
            }
        }

        // Airline-level match
        if ($event->airline_id && $leg->airline_name) {
            $airline = \App\Models\Airline::find($event->airline_id);
            if ($airline && stripos($leg->airline_name, $airline->name) !== false) {
                return true;
            }
        }

        return false;
    }

    private function buildMatchReason(EocEvent $event, array $matchingLegs): string
    {
        $legNums = implode(', ', array_map(fn($l) => "Leg {$l->leg_order}", $matchingLegs));
        $scope = ucfirst($event->scope);
        return "EOC event '{$event->event_type}' ({$scope} scope) matches {$legNums} — airports/dates overlap.";
    }

    /**
     * Process retro-matching for a new/updated EOC event.
     * Creates notifications for affected claims.
     */
    public function processEvent(EocEvent $event): array
    {
        $affected = $this->findAffectedClaims($event);
        $notified = 0;

        foreach ($affected as $item) {
            $claim = $item['claim'];

            // Immediate alert if claim is escalated to lawyer
            if ($claim->isEscalated()) {
                \App\Services\Claims\NotificationService::sendImmediate(
                    $claim->assigned_to ?? 1,
                    "EOC evidence matches escalated claim #{$claim->internal_id}",
                    $item['match_reason'],
                    $claim->id,
                    $event->id
                );
            } else {
                \App\Services\Claims\NotificationService::queueDigest(
                    $claim->assigned_to ?? 1,
                    "EOC evidence matches open claim #{$claim->internal_id}",
                    $item['match_reason'],
                    $claim->id,
                    $event->id
                );
            }

            $notified++;
        }

        \App\Models\AuditLog::record('retro_match', 'EocEvent', $event->id, [
            'affected_claims' => count($affected),
            'notified'        => $notified,
        ]);

        return $affected;
    }
}
