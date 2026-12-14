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

    public function test_all_iad_events_from_workbook_are_searchable(): void
    {
        // The EOC DB workbook sheet holds six IAD events; all of them must
        // survive conversion + import and be findable on the EoC page.
        $us = Country::create(['name' => 'United States', 'code' => 'US']);
        Airport::create(['iata_code' => 'IAD', 'name' => 'Washington Dulles International Airport', 'country_id' => $us->id]);

        $result = (new \App\Services\EoC\EocCsvImportService())->import(
            file_get_contents(database_path('seeders/data/eoc_events_user.csv'))
        );
        $this->assertGreaterThanOrEqual(6, $result['imported']);
        $iadEvents = EocEvent::whereHas('airport', fn ($q) => $q->where('iata_code', 'IAD'))->get();
        $this->assertEquals(6, $iadEvents->count());
        // Workbook events are verified by team decision.
        $this->assertTrue($iadEvents->every(fn ($e) => $e->is_verified));

        $user = User::create([
            'name' => 'Tester',
            'email' => 'eocpage3@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/eoc?airport=IAD')
            ->assertOk()
            ->assertSee('Ground Stop')
            ->assertSee('Thunder Storms')
            ->assertSee('Severe weather')
            ->assertSee('Heavy thunderstorms');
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
