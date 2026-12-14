<?php

namespace Tests\Feature;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Services\EoC\EocCsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EocImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_creates_events_with_european_dates_and_dedupes(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);
        Airline::create(['name' => 'British Airways', 'iata_code' => 'BA', 'country_id' => $country->id]);

        $csv = "event_type,description,start_date,end_date,airport_code,airline_code,country_code,scope,source_url,source_name,grade,is_verified\n";
        $csv .= "airline_strike,Test strike at Heathrow,14/05/2026,15/05/2026,LHR,BA,GB,airport,https://example.com/a,Example,reputable_reporting,1\n";
        $csv .= "airline_strike,Test strike at Heathrow,14/05/2026,15/05/2026,LHR,BA,GB,airport,https://example.com/a,Example,reputable_reporting,1\n";
        $csv .= "airport_closure,Unknown airport event,2026-01-01,,XXX,,,airport,https://example.com/b,Example,unverified_lead,0\n";
        $csv .= "weather,Bad date event,32/13/2026,,LHR,,,airport,https://example.com/c,Example,unverified_lead,0\n";

        $result = (new EocCsvImportService())->import($csv);

        $this->assertSame(1, $result['imported']);
        $this->assertSame(1, $result['skipped']);
        $this->assertCount(2, $result['errors']);

        $event = EocEvent::firstOrFail();
        $this->assertSame('2026-05-14', $event->start_date->format('Y-m-d'));
        $this->assertSame('2026-05-15', $event->end_date->format('Y-m-d'));
        $this->assertTrue($event->is_verified);

        // The importer learns trusted publishers from verified rows.
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'example.com', 'tier' => 'Reputable']);
    }
}
