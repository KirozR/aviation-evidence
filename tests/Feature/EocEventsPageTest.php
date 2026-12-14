<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EocEventsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_eoc_page_lists_events_and_filters_by_airport_and_dash_date(): void
    {
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $de = Country::create(['name' => 'Germany', 'code' => 'DE']);
        $lhr = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $gb->id]);
        $fra = Airport::create(['iata_code' => 'FRA', 'name' => 'Frankfurt Main Airport', 'country_id' => $de->id]);
        EocEvent::create([
            'event_type' => 'airline_strike',
            'description' => 'Heathrow strike event for page test',
            'start_date' => '2026-05-14',
            'end_date' => '2026-05-14',
            'airport_id' => $lhr->id,
            'country_id' => $gb->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);
        EocEvent::create([
            'event_type' => 'weather',
            'description' => 'Frankfurt storm event for page test',
            'start_date' => '2024-03-07',
            'airport_id' => $fra->id,
            'country_id' => $de->id,
            'scope' => 'airport',
            'grade' => 'reputable_reporting',
            'is_verified' => true,
        ]);

        $user = User::create([
            'name' => 'Tester',
            'email' => 'eocpage@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/eoc?airport=LHR&date_from=01-01-2026&date_to=31-12-2026')
            ->assertOk()
            ->assertSee('EOC Events Database')
            ->assertSee('Heathrow strike event for page test')
            ->assertDontSee('Frankfurt storm event for page test');
    }

    public function test_eoc_page_shows_all_events_without_filters(): void
    {
        $user = User::create([
            'name' => 'Tester',
            'email' => 'eocpage2@example.com',
            'password' => 'password',
            'role' => 'Agent',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/eoc')
            ->assertOk()
            ->assertSee('EOC Events Database');
    }
}
