<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\User;
use App\Services\EoC\EocCsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EocExportTest extends TestCase
{
    use RefreshDatabase;

    private function makeEvent(Airport $airport, string $description, string $start, bool $verified = true): EocEvent
    {
        return EocEvent::create([
            'event_type' => 'thunderstorms',
            'description' => $description,
            'start_date' => $start,
            'end_date' => $start,
            'airport_id' => $airport->id,
            'country_id' => $airport->country_id,
            'scope' => 'airport',
            'source_url' => 'https://www.reuters.com/weather/'.$description,
            'source_name' => 'Reuters',
            'grade' => 'reputable_reporting',
            'is_verified' => $verified,
        ]);
    }

    private function seededUser(): User
    {
        return User::create([
            'name' => 'Exporter',
            'email' => 'exporter@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    public function test_export_downloads_period_filtered_csv_in_workbook_format(): void
    {
        $country = Country::create(['name' => 'United States', 'code' => 'US']);
        $iad = Airport::create(['iata_code' => 'IAD', 'name' => 'Washington Dulles International Airport', 'country_id' => $country->id]);
        $this->makeEvent($iad, 'In period storm', '2026-05-14');
        $this->makeEvent($iad, 'Out of period storm', '2024-05-14');
        $unverified = $this->makeEvent($iad, 'Unverified lead storm', '2026-06-01', verified: false);

        // DD-MM-YYYY dash dates must work just like DD/MM/YYYY.
        $response = $this->actingAs($this->seededUser())
            ->get('/eoc/export?airport=IAD&date_from=01-01-2026&date_to=31-12-2026');

        $response->assertOk();
        $csv = $response->streamedContent();

        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertStringContainsString('DATEAirport,event_type,description,start_date,end_date,airport_code', $lines[0]);
        $this->assertStringContainsString('source_url,source_name,grade,is_verified,decision', $lines[0]);
        // Header + only the two 2026 events.
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('In period storm', $csv);
        $this->assertStringContainsString('Unverified lead storm', $csv);
        $this->assertStringNotContainsString('Out of period storm', $csv);

        // Workbook semantics: serial+airport DATEAirport key, REJECT decision
        // only for verified events.
        $this->assertStringContainsString('46156IAD,thunderstorms,"In period storm",2026-05-14,2026-05-14,IAD', $csv);
        $this->assertStringContainsString(',reputable_reporting,1,REJECT,', $csv);
        $this->assertStringContainsString(',reputable_reporting,0,,', $csv);

        // Round-trip: the exported file re-imports without duplicating.
        $before = EocEvent::count();
        $result = (new EocCsvImportService())->import($csv);
        $this->assertSame(0, $result['imported']);
        $this->assertSame($before, EocEvent::count());
        $this->assertNotNull($unverified->fresh());
    }

    public function test_export_without_filters_downloads_whole_database(): void
    {
        $country = Country::create(['name' => 'Spain', 'code' => 'ES']);
        $bcn = Airport::create(['iata_code' => 'BCN', 'name' => 'Barcelona', 'country_id' => $country->id]);
        $this->makeEvent($bcn, 'Old event one', '2020-03-01');
        $this->makeEvent($bcn, 'New event two', '2026-03-01');

        $response = $this->actingAs($this->seededUser())->get('/eoc/export');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Old event one', $csv);
        $this->assertStringContainsString('New event two', $csv);
    }

    public function test_export_rejects_invalid_period_and_requires_auth(): void
    {
        $this->get('/eoc/export')->assertRedirect('/login');

        $this->actingAs($this->seededUser())
            ->get('/eoc/export?date_from=32/13/2026')
            ->assertRedirect('/eoc?date_from=32%2F13%2F2026')
            ->assertSessionHas('error');
    }
}
