<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EocEventManagementTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => $email,
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    private function makeEvent(): EocEvent
    {
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $lhr = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);

        return EocEvent::create([
            'event_type' => 'airline_strike',
            'description' => 'Original strike description',
            'start_date' => '2026-05-14',
            'end_date' => '2026-05-14',
            'airport_id' => $lhr->id,
            'country_id' => $gb->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);
    }

    public function test_eoc_index_shows_edit_and_delete_actions(): void
    {
        $user = $this->makeUser('eoc-actions@example.com');
        $this->makeEvent();

        $this->actingAs($user)
            ->get(route('eoc.index'))
            ->assertOk()
            ->assertSee('Original strike description')
            ->assertSee('Edit')
            ->assertSee('Delete');
    }

    public function test_eoc_event_can_be_edited(): void
    {
        $user = $this->makeUser('eoc-edit@example.com');
        $event = $this->makeEvent();

        $this->actingAs($user)
            ->get(route('eoc.edit', $event))
            ->assertOk()
            ->assertSee('Original strike description');

        // is_verified intentionally omitted (unticked checkbox unsets it) and
        // affected_airports mixes case/spacing that must be normalized.
        $this->actingAs($user)
            ->put(route('eoc.update', $event), [
                'event_type' => 'weather',
                'description' => 'Updated storm description',
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-02',
                'country_id' => $event->country_id,
                'airport_id' => $event->airport_id,
                'scope' => 'airport',
                'grade' => 'official_record',
                'affected_airports' => 'lhr, LGW',
            ])
            ->assertRedirect(route('eoc.index'));

        $this->assertDatabaseHas('eoc_events', [
            'id' => $event->id,
            'event_type' => 'weather',
            'description' => 'Updated storm description',
            'grade' => 'official_record',
            'is_verified' => false,
        ]);

        $this->assertEquals(['LHR', 'LGW'], $event->fresh()->affected_airports);
    }

    public function test_eoc_event_update_rejects_end_before_start(): void
    {
        $user = $this->makeUser('eoc-edit-invalid@example.com');
        $event = $this->makeEvent();

        $this->actingAs($user)
            ->put(route('eoc.update', $event), [
                'event_type' => 'weather',
                'description' => 'Bad dates',
                'start_date' => '2026-06-10',
                'end_date' => '2026-06-01',
                'scope' => 'airport',
                'grade' => 'official_record',
            ])
            ->assertSessionHasErrors(['end_date']);
    }

    public function test_eoc_event_can_be_deleted(): void
    {
        $user = $this->makeUser('eoc-delete@example.com');
        $event = $this->makeEvent();

        $this->actingAs($user)
            ->delete(route('eoc.destroy', $event))
            ->assertRedirect(route('eoc.index'));

        $this->assertDatabaseMissing('eoc_events', ['id' => $event->id]);
    }
}
