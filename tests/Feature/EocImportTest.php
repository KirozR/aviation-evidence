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

        $result = (new EocCsvImportService)->import($csv);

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

    public function test_reimport_upgrades_existing_event_with_link_and_verification(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $lhr = Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $header = "event_type,description,start_date,end_date,airport_code,airline_code,country_code,scope,source_url,source_name,grade,is_verified\n";

        // First import: unverified lead without a link.
        $lead = $header."weather,Storm at Heathrow,2026-05-14,,LHR,,,airport,,ReFly EoC DB (workbook import),unverified_lead,0\n";
        $first = (new EocCsvImportService)->import($lead);
        $this->assertSame(1, $first['imported']);

        // Reimport of the same event now carrying its source link enriches
        // the existing row instead of duplicating or dropping it.
        $linked = $header."weather,Storm at Heathrow,2026-05-14,,LHR,,,airport,https://www.reuters.com/world/storm,Reuters,reputable_reporting,1\n";
        $second = (new EocCsvImportService)->import($linked);

        $this->assertSame(0, $second['imported']);
        $this->assertSame(1, $second['updated']);
        $this->assertDatabaseCount('eoc_events', 1);

        $event = EocEvent::firstOrFail();
        $this->assertTrue($event->is_verified);
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertSame('https://www.reuters.com/world/storm', $event->source_url);
        $this->assertDatabaseHas('trusted_domains', ['domain' => 'reuters.com', 'tier' => 'Reputable']);

        // A third identical import is a plain skip (nothing left to change).
        $third = (new EocCsvImportService)->import($linked);
        $this->assertSame(1, $third['skipped']);
        $this->assertSame(0, $third['updated']);
    }

    public function test_missing_grade_defaults_to_unverified_lead_and_does_not_learn_domain(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $header = "event_type,description,start_date,end_date,airport_code,airline_code,country_code,scope,source_url,source_name,grade,is_verified\n";
        $csv = $header."weather,Storm at Heathrow,2026-05-14,,LHR,,,airport,https://somenews.example/storm,Some News,,1\n";

        $result = (new EocCsvImportService)->import($csv);

        $this->assertSame(1, $result['imported']);
        $event = EocEvent::firstOrFail();
        $this->assertSame('unverified_lead', $event->grade);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'somenews.example']);
    }

    public function test_unverified_reputable_row_does_not_learn_domain(): void
    {
        $country = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'country_id' => $country->id]);

        $header = "event_type,description,start_date,end_date,airport_code,airline_code,country_code,scope,source_url,source_name,grade,is_verified\n";
        $csv = $header."weather,Storm at Heathrow,2026-05-14,,LHR,,,airport,https://othernews.example/storm,Other News,reputable_reporting,0\n";

        $result = (new EocCsvImportService)->import($csv);

        $this->assertSame(1, $result['imported']);
        $event = EocEvent::firstOrFail();
        $this->assertSame('reputable_reporting', $event->grade);
        $this->assertFalse($event->is_verified);
        $this->assertDatabaseMissing('trusted_domains', ['domain' => 'othernews.example']);
    }
}
