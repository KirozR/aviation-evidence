<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClaimsIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_id_links_to_claim_details_and_table_scrolls_horizontally(): void
    {
        $claim = Claim::create([
            'internal_id' => 'CLM-LINK-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'FR2918',
            'dep_airport' => 'STN',
            'arr_airport' => 'BCN',
            'dep_date' => '2026-05-14',
        ]);

        $user = User::create([
            'name' => 'Tester',
            'email' => 'claims-index@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/claims')
            ->assertOk()
            // The Internal ID itself is a hyperlink to the claim details.
            ->assertSee('href="'.route('claims.show', $claim).'"', false)
            ->assertSee('CLM-LINK-1')
            // On narrow windows the table wrapper scrolls sideways instead
            // of crushing the columns.
            ->assertSee('overflow-x-auto', false)
            ->assertSee('min-w-[760px]', false);
    }
}
