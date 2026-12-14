<?php

namespace Tests\Feature;

use App\Models\Airline;
use App\Models\AirlineSubmissionProfile;
use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\ClaimSubmissionDraft;
use App\Models\Country;
use App\Models\User;
use Database\Seeders\AirlineSubmissionProfilesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AirlineSubmissionDraftTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $role = 'Admin', ?int $assignedTo = null): User
    {
        return User::create([
            'name' => 'Tester '.$email,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function makeClaimWithProfile(?int $assignedTo = null): Claim
    {
        $country = Country::create(['name' => 'Ireland', 'code' => 'IE']);
        $airline = Airline::create(['name' => 'Ryanair', 'iata_code' => 'FR', 'country_id' => $country->id]);
        AirlineSubmissionProfile::create([
            'airline_id' => $airline->id,
            'airline_name_raw' => 'Ryanair (FR)',
            'airline_name_bare' => 'Ryanair',
            'iata_code' => 'FR',
            'submission_method' => 'webform_with_attachment',
            'main_email' => null,
            'webform_url' => 'https://www.ryanair.com/gb/en/forms/refunds',
            'requires_pnr' => true,
            'requires_ticket' => false,
            'requirements' => 'Boarding pass copy',
            'is_active' => true,
        ]);

        $claim = Claim::create([
            'internal_id' => 'CLM-DRAFT-1',
            'booking_ref' => 'BK-DRAFT',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
            'assigned_to' => $assignedTo,
            'eoc_recommendation' => 'Pursue',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            // No airline_name: profile must match by flight-number prefix FR.
            'flight_number' => 'FR2918',
            'dep_airport' => 'STN',
            'arr_airport' => 'BCN',
            'dep_date' => '2026-05-14',
            'delay_minutes' => 300,
        ]);

        return $claim;
    }

    public function test_seeder_imports_sanitized_profiles_and_links_by_code(): void
    {
        $country = Country::create(['name' => 'Greece', 'code' => 'GR']);
        $aegean = Airline::create(['name' => 'Aegean Airlines', 'iata_code' => 'A3', 'country_id' => $country->id]);

        $this->seed(AirlineSubmissionProfilesSeeder::class);

        $this->assertEquals(342, AirlineSubmissionProfile::count());
        $profile = AirlineSubmissionProfile::where('iata_code', 'A3')->first();
        $this->assertNotNull($profile);
        $this->assertEquals($aegean->id, $profile->airline_id);
        $this->assertTrue(AirlineSubmissionProfile::whereNotNull('airline_id')->exists());

        // Sanitized: no credential text anywhere in the imported data.
        foreach (AirlineSubmissionProfile::all() as $p) {
            $blob = strtolower(implode(' ', array_filter([
                $p->submission_raw, $p->requirements, $p->other_links, $p->pnr_ticket_note,
            ])));
            $this->assertStringNotContainsString('password', $blob);
            $this->assertDoesNotMatchRegularExpression('/\b(log\s*in|login|username|pass|passcode)\b[^,;()]*?:\s*\S+/i', $blob);
            $this->assertStringNotContainsString('@refly.org', $blob);
        }
    }

    public function test_human_can_prepare_and_approve_draft_and_nothing_is_sent(): void
    {
        Mail::fake();
        $claim = $this->makeClaimWithProfile();
        $admin = $this->makeUser('draft-admin@example.com');

        $this->actingAs($admin)
            ->post("/claims/{$claim->id}/submission-draft")
            ->assertRedirect("/claims/{$claim->id}");

        $draft = ClaimSubmissionDraft::first();
        $this->assertNotNull($draft);
        $this->assertEquals('draft', $draft->status);
        $this->assertStringContainsString('BK-DRAFT', $draft->body);
        $this->assertStringContainsString('FR2918', $draft->body);
        $this->assertStringContainsString('PNR (mandatory)', $draft->body);
        $this->assertStringContainsString('Webform (with attachment)', $draft->channel_snapshot);

        $this->actingAs($admin)
            ->post("/claims/{$claim->id}/submission-drafts/{$draft->id}/approve")
            ->assertRedirect("/claims/{$claim->id}");

        $draft->refresh();
        $this->assertEquals('approved', $draft->status);
        $this->assertEquals($admin->id, $draft->approved_by);
        $this->assertNotNull($draft->approved_at);

        // Approval is internal only: no mail left the tool.
        Mail::assertNothingSent();
    }

    public function test_agent_assigned_to_someone_else_cannot_prepare_draft(): void
    {
        $claim = $this->makeClaimWithProfile(assignedTo: $this->makeUser('owner@example.com', 'Agent')->id);
        $intruder = $this->makeUser('intruder@example.com', 'Agent');

        $this->actingAs($intruder)
            ->post("/claims/{$claim->id}/submission-draft")
            ->assertForbidden();

        $this->assertEquals(0, ClaimSubmissionDraft::count());
    }

    public function test_draft_requires_matching_profile(): void
    {
        $claim = Claim::create([
            'internal_id' => 'CLM-DRAFT-2',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'airline_name' => 'Unknown Air',
            'flight_number' => 'ZZ999',
            'dep_airport' => 'AAA',
            'arr_airport' => 'BBB',
            'dep_date' => '2026-05-14',
        ]);
        ClaimLeg::where('claim_id', $claim->id)->update(['dep_airport' => 'STN', 'arr_airport' => 'BCN']);

        $admin = $this->makeUser('draft-admin2@example.com');

        $this->actingAs($admin)
            ->post("/claims/{$claim->id}/submission-draft")
            ->assertRedirect("/claims/{$claim->id}")
            ->assertSessionHas('error');

        $this->assertEquals(0, ClaimSubmissionDraft::count());
    }
}
