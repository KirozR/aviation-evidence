<?php

namespace App\Services\Claims;

use App\Models\AirlineSubmissionProfile;
use App\Models\Claim;
use App\Models\ClaimSubmissionDraft;
use App\Models\User;
use LogicException;

/**
 * Prepares a submission draft to an airline from a claim and its
 * recorded submission profile (email/webform/post channel + requirements).
 *
 * The tool NEVER contacts the airline: drafts are only stored for a
 * human to review, approve and then send themselves through the
 * airline's own channel.
 */
class AirlineSubmissionDraftService
{
    /**
     * Find the submission profile for the claim's operating airline,
     * matching legs in order by airline name, then flight-number prefix.
     */
    public function profileForClaim(Claim $claim): ?AirlineSubmissionProfile
    {
        $claim->loadMissing('legs');
        $profiles = AirlineSubmissionProfile::with('airline')
            ->where('is_active', true)
            ->get();

        $byName = [];
        $byCode = [];
        foreach ($profiles as $profile) {
            foreach ([$profile->airline_name_bare, $profile->airline_name_raw, $profile->airline?->name] as $name) {
                if ($name) {
                    $byName[$this->normalizeName($name)] ??= $profile;
                }
            }
            foreach ([$profile->iata_code, $profile->airline?->iata_code] as $code) {
                if ($code) {
                    $byCode[strtoupper($code)] ??= $profile;
                }
            }
        }

        foreach ($claim->legs()->orderBy('leg_order')->get() as $leg) {
            if ($leg->airline_name && isset($byName[$this->normalizeName($leg->airline_name)])) {
                return $byName[$this->normalizeName($leg->airline_name)];
            }
            $code = $this->flightNumberCode((string) $leg->flight_number);
            if ($code !== '' && isset($byCode[$code])) {
                return $byCode[$code];
            }
        }

        return null;
    }

    public function createDraft(Claim $claim, User $preparedBy): ClaimSubmissionDraft
    {
        $profile = $this->profileForClaim($claim);
        if ($profile === null) {
            throw new LogicException('No airline submission profile matches this claim.');
        }

        $claim->loadMissing(['legs', 'attachments']);

        return ClaimSubmissionDraft::create([
            'claim_id' => $claim->id,
            'airline_submission_profile_id' => $profile->id,
            'airline_name_snapshot' => $profile->airline?->name ?? $profile->airline_name_bare ?? $profile->airline_name_raw,
            'channel_snapshot' => $profile->channelInstruction(),
            'subject' => $this->subjectFor($claim),
            'body' => $this->bodyFor($claim, $profile),
            'status' => 'draft',
            'prepared_by' => $preparedBy->id,
        ]);
    }

    public function subjectFor(Claim $claim): string
    {
        $flights = $claim->legs->pluck('flight_number')->filter()->implode(', ');
        $booking = $claim->booking_ref ?: $claim->internal_id;

        return "Flight compensation claim ({$claim->jurisdiction}) — booking {$booking}".($flights !== '' ? " — flights {$flights}" : '');
    }

    public function bodyFor(Claim $claim, AirlineSubmissionProfile $profile): string
    {
        $airlineName = $profile->airline?->name ?? $profile->airline_name_bare ?? $profile->airline_name_raw;

        $lines = [];
        $lines[] = "Dear {$airlineName} team,";
        $lines[] = '';
        $lines[] = 'We submit a flight compensation claim under '.$claim->jurisdiction.' for the following booking:';
        $lines[] = '';
        $lines[] = 'Booking reference: '.($claim->booking_ref ?: '[to be added by sender]');
        $lines[] = 'Our claim reference: '.$claim->internal_id;
        $lines[] = 'Claim type: '.str_replace('_', ' ', (string) $claim->claim_type);
        $lines[] = '';
        $lines[] = 'Flight(s):';
        foreach ($claim->legs as $leg) {
            $lines[] = "- {$leg->flight_number} on {$leg->dep_date?->format('d/m/Y')}: {$leg->dep_airport} → {$leg->arr_airport}"
                .($leg->delay_minutes !== null ? " (delay recorded: {$leg->delay_minutes} minutes)" : '');
        }

        if ($claim->eoc_recommendation) {
            $lines[] = '';
            $lines[] = 'Our assessment outcome: '.$claim->eoc_recommendation.'.';
        }

        if ($claim->attachments->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Supporting evidence attached: '.$claim->attachments->pluck('file_name')->implode(', ').'.';
        }

        $requirements = [];
        if ($profile->requires_pnr) {
            $requirements[] = 'PNR (mandatory)';
        }
        if ($profile->requires_ticket) {
            $requirements[] = 'Ticket number (mandatory)';
        }
        if ($profile->requirements) {
            $requirements[] = $profile->requirements;
        }
        if ($requirements !== []) {
            $lines[] = '';
            $lines[] = 'Documents included per your requirements: '.implode('; ', $requirements).'.';
        }

        $lines[] = '';
        $lines[] = '[Passenger name and contact details to be added by the sender before submission.]';
        $lines[] = '';
        $lines[] = 'Please confirm receipt of this claim. Thank you.';
        $lines[] = '';
        $lines[] = 'Kind regards';

        return implode("\n", $lines);
    }

    private function flightNumberCode(string $flightNumber): string
    {
        return preg_match('/^\s*([A-Za-z]{2,3})\s*\d/', $flightNumber, $m) ? strtoupper($m[1]) : '';
    }

    private function normalizeName(string $name): string
    {
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(trim($name))) ?? '';

        return trim(preg_replace('/\s+/', ' ', $normalized) ?? '');
    }
}
