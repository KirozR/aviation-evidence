<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\EocEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClaimEditTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Editor',
            'email' => 'editor@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    private function makeClaimWithLeg(): Claim
    {
        $claim = Claim::create([
            'internal_id' => 'CLM-EDIT-1',
            'booking_ref' => 'BK-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'FR2918',
            'airline_name' => 'Ryanair',
            'dep_airport' => 'STN',
            'arr_airport' => 'BCN',
            'dep_date' => '2026-05-14',
            'dep_time' => '08:30',
            'delay_minutes' => 200,
        ]);

        return $claim;
    }

    public function test_edit_page_shows_current_flight_details_as_editable_fields(): void
    {
        $claim = $this->makeClaimWithLeg();

        $this->actingAs($this->makeAdmin())
            ->get(route('claims.edit', $claim))
            ->assertOk()
            ->assertSee('CLM-EDIT-1')
            ->assertSee('BK-1')
            ->assertSee('FR2918')
            ->assertSee('Ryanair')
            ->assertSee('STN')
            ->assertSee('BCN')
            ->assertSee('14/05/2026')
            ->assertSee('200');
    }

    public function test_update_changes_flight_route_date_and_clears_stale_results(): void
    {
        $claim = $this->makeClaimWithLeg();
        $event = EocEvent::create([
            'event_type' => 'weather',
            'description' => 'Old test event',
            'start_date' => '2026-05-14',
            'end_date' => '2026-05-14',
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);
        $leg = $claim->legs()->first();
        $leg->update([
            'eoc_status' => 'eoc_confirmed',
            'eoc_message' => 'Old message',
            'eoc_event_id' => $event->id,
        ]);
        $claim->update([
            'eoc_status' => 'eoc_confirmed',
            'eoc_recommendation' => 'Recommend Closure',
            'ai_triage' => ['category' => 'weather'],
        ]);

        $this->actingAs($this->makeAdmin())
            ->put(route('claims.update', $claim), [
                'internal_id' => 'CLM-EDIT-2',
                'booking_ref' => 'BK-2',
                'jurisdiction' => 'UK261',
                'claim_type' => 'cancellation',
                'status' => 'in_progress',
                'refusal_reason' => 'Technical fault',
                'legs' => [[
                    'flight_number' => 'BA2490',
                    'airline_name' => 'British Airways',
                    'dep_airport' => 'LHR',
                    'arr_airport' => 'FCO',
                    'dep_date' => '10/12/2026',
                    'dep_time' => '09:15',
                    'arr_time' => '12:40',
                    'delay_minutes' => 180,
                ]],
            ])
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();
        $this->assertSame('CLM-EDIT-2', $claim->internal_id);
        $this->assertSame('UK261', $claim->jurisdiction);
        $this->assertSame('cancellation', $claim->claim_type);
        $this->assertNull($claim->eoc_status);
        $this->assertNull($claim->ai_triage);

        $leg = $claim->legs()->first()->fresh();
        $this->assertSame('BA2490', $leg->flight_number);
        $this->assertSame('LHR', $leg->dep_airport);
        $this->assertSame('FCO', $leg->arr_airport);
        $this->assertSame('2026-12-10', $leg->dep_date->format('Y-m-d'));
        $this->assertSame(180, $leg->delay_minutes);
        $this->assertNull($leg->eoc_event_id);
        $this->assertNull($leg->eoc_status);
    }

    public function test_update_without_leg_changes_keeps_existing_assessment(): void
    {
        $claim = $this->makeClaimWithLeg();
        $event = EocEvent::create([
            'event_type' => 'weather',
            'description' => 'Kept test event',
            'start_date' => '2026-05-14',
            'end_date' => '2026-05-14',
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);
        $claim->legs()->first()->update([
            'eoc_status' => 'eoc_confirmed',
            'eoc_message' => 'Kept message',
            'eoc_event_id' => $event->id,
        ]);
        $claim->update(['eoc_status' => 'eoc_confirmed', 'eoc_recommendation' => 'Recommend Closure']);

        $this->actingAs($this->makeAdmin())
            ->put(route('claims.update', $claim), [
                'internal_id' => 'CLM-EDIT-1',
                'booking_ref' => 'BK-1',
                'jurisdiction' => 'EC261',
                'claim_type' => 'delay',
                'status' => 'on_hold',
                'legs' => [[
                    'flight_number' => 'FR2918',
                    'airline_name' => 'Ryanair',
                    'dep_airport' => 'STN',
                    'arr_airport' => 'BCN',
                    'dep_date' => '2026-05-14',
                    'dep_time' => '08:30',
                    'delay_minutes' => 200,
                ]],
            ])
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();
        $this->assertSame('on_hold', $claim->status);
        $this->assertSame('eoc_confirmed', $claim->eoc_status);
        $this->assertSame($event->id, $claim->legs()->first()->fresh()->eoc_event_id);
    }
}
