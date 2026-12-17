<?php

namespace Tests\Feature;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\Country;
use App\Models\EocEvent;
use App\Services\Claims\ClaimAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClaimAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeClaim(string $flightNumber, string $depDate): Claim
    {
        $country = Country::create(['name' => 'Spain', 'code' => 'ES']);
        Airport::create(['iata_code' => 'BCN', 'name' => 'Barcelona', 'country_id' => $country->id]);
        Airport::create(['iata_code' => 'MAD', 'name' => 'Madrid', 'country_id' => $country->id]);
        Airline::create(['name' => 'Vueling', 'iata_code' => 'VY', 'country_id' => $country->id]);

        $claim = Claim::create([
            'internal_id' => 'CLM-ASSESS-1',
            'booking_ref' => 'BK-ASSESS',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => $flightNumber,
            'airline_name' => 'Vueling',
            'dep_airport' => 'BCN',
            'arr_airport' => 'MAD',
            'dep_date' => $depDate,
            'delay_minutes' => 240,
        ]);

        return $claim;
    }

    public function test_airline_scope_event_marks_leg_as_eoc_and_recommends_closure(): void
    {
        $claim = $this->makeClaim('VY1234', '2026-06-15');
        $airline = Airline::where('iata_code', 'VY')->first();
        $event = EocEvent::create([
            'event_type' => 'airline_strike',
            'description' => 'Vueling cabin crew strike (test event)',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-16',
            'airline_id' => $airline->id,
            'scope' => 'airline',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);

        $result = app(ClaimAssessmentService::class)->assess($claim);

        $this->assertEquals('eoc_confirmed', $result['booking_status']);
        $this->assertEquals('Recommend Closure', $result['recommendation']);
        $this->assertEquals($event->id, $claim->legs()->first()->fresh()->eoc_event_id);
        $this->assertEquals('eoc_confirmed', $claim->fresh()->eoc_status);
    }

    public function test_no_matching_event_recommends_pursue(): void
    {
        $claim = $this->makeClaim('VY1234', '2026-06-15');

        $result = app(ClaimAssessmentService::class)->assess($claim);

        $this->assertEquals('no_eoc', $result['booking_status']);
        $this->assertEquals('Pursue', $result['recommendation']);
    }

    public function test_assessment_links_both_departure_and_arrival_events(): void
    {
        $claim = $this->makeClaim('VY1234', '2026-06-15');
        $bcn = Airport::where('iata_code', 'BCN')->firstOrFail();
        $mad = Airport::where('iata_code', 'MAD')->firstOrFail();

        $depEvent = EocEvent::create([
            'event_type' => 'airport_closure',
            'description' => 'Barcelona airport closure (test event)',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
            'airport_id' => $bcn->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);
        $arrEvent = EocEvent::create([
            'event_type' => 'weather',
            'description' => 'Madrid airport weather closure (test event)',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
            'airport_id' => $mad->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);

        $result = app(ClaimAssessmentService::class)->assess($claim);

        $leg = $claim->legs()->first()->fresh();
        $this->assertEquals($depEvent->id, $leg->eoc_event_id);
        $this->assertEquals($arrEvent->id, $leg->arr_eoc_event_id);
        $this->assertEquals('eoc_confirmed', $result['booking_status']);
        $this->assertEquals('both', $result['leg_results'][0]['affected_leg']);
        $this->assertStringContainsString('Barcelona airport closure (test event)', $result['leg_results'][0]['message']);
        $this->assertStringContainsString('Madrid airport weather closure (test event)', $result['leg_results'][0]['message']);
    }

    public function test_unverified_lead_only_event_does_not_reject_claim(): void
    {
        $claim = $this->makeClaim('VY1234', '2026-06-15');
        $bcn = Airport::where('iata_code', 'BCN')->firstOrFail();

        EocEvent::create([
            'event_type' => 'airport_closure',
            'description' => 'Unverified lead about Barcelona closure',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
            'airport_id' => $bcn->id,
            'scope' => 'airport',
            'grade' => 'unverified_lead',
            'is_verified' => false,
        ]);

        $result = app(ClaimAssessmentService::class)->assess($claim);

        $this->assertEquals('no_eoc', $result['booking_status']);
        $this->assertEquals('Pursue', $result['recommendation']);
        $this->assertNull($claim->legs()->first()->fresh()->eoc_event_id);
    }

    public function test_verified_official_event_preferred_over_unverified_reputable(): void
    {
        $claim = $this->makeClaim('VY1234', '2026-06-15');
        $bcn = Airport::where('iata_code', 'BCN')->firstOrFail();

        EocEvent::create([
            'event_type' => 'airport_closure',
            'description' => 'Reputable but unreviewed Barcelona closure report',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
            'airport_id' => $bcn->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => false,
        ]);
        $official = EocEvent::create([
            'event_type' => 'airport_closure',
            'description' => 'Official Barcelona closure record',
            'start_date' => '2026-06-15',
            'end_date' => '2026-06-15',
            'airport_id' => $bcn->id,
            'scope' => 'airport',
            'grade' => 'official_record',
            'is_verified' => true,
        ]);

        $result = app(ClaimAssessmentService::class)->assess($claim);

        $this->assertEquals($official->id, $claim->legs()->first()->fresh()->eoc_event_id);
        $this->assertStringContainsString('Official Barcelona closure record', $result['leg_results'][0]['message']);
        $this->assertEquals('Recommend Closure', $result['recommendation']);
    }
}
