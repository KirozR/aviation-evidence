<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\User;
use App\Services\Claims\CsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClaimImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_creates_claims(): void
    {
        $csv = "internal_id,booking_ref,flight_number,airline,dep_airport,arr_airport,dep_date,delay_minutes,status,refusal_reason,jurisdiction\n";
        $csv .= "CLM-001,BK001,VY1234,Vueling,BCN,LHR,2026-11-11,540,open,Spain general strike,EC261\n";
        $csv .= "CLM-002,BK002,SK1234,SAS,OSL,CPH,2026-11-11,120,open,Weather,EC261\n";

        $service = new CsvImportService();
        $result = $service->import($csv);

        $this->assertEquals(2, $result['imported']);
        $this->assertEquals(0, $result['skipped']);
        $this->assertEmpty($result['errors']);
        $this->assertDatabaseHas('claims', ['internal_id' => 'CLM-001']);
        $this->assertDatabaseHas('claims', ['internal_id' => 'CLM-002']);
    }

    public function test_csv_import_is_idempotent(): void
    {
        $csv = "internal_id,booking_ref,flight_number,airline,dep_airport,arr_airport,dep_date,delay_minutes,status,refusal_reason,jurisdiction\n";
        $csv .= "CLM-001,BK001,VY1234,Vueling,BCN,LHR,2026-11-11,540,open,Spain general strike,EC261\n";

        $service = new CsvImportService();
        $service->import($csv);
        $result = $service->import($csv);

        $this->assertEquals(0, $result['imported']);
        $this->assertEquals(1, $result['skipped']);
    }

    public function test_multi_leg_booking_imported(): void
    {
        $csv = "internal_id,booking_ref,flight_number,airline,dep_airport,arr_airport,dep_date,delay_minutes,status,refusal_reason,jurisdiction\n";
        $csv .= "CLM-003,BK003,SK100,SAS,OSL,CPH,2026-11-11,60,open,Weather,EC261\n";
        $csv .= "CLM-003,BK003,SK200,SAS,CPH,LHR,2026-11-11,30,open,Weather,EC261\n";

        $service = new CsvImportService();
        $result = $service->import($csv);

        $this->assertEquals(1, $result['imported']);
        $claim = Claim::where('internal_id', 'CLM-003')->first();
        $this->assertCount(2, $claim->legs);
        $this->assertEquals('OSL', $claim->legs->first()->dep_airport);
        $this->assertEquals('LHR', $claim->legs->last()->arr_airport);
    }

    public function test_csv_import_reports_errors(): void
    {
        $csv = "internal_id,booking_ref,flight_number,airline,dep_airport,arr_airport,dep_date,delay_minutes,status,refusal_reason,jurisdiction\n";
        $csv .= "CLM-004,BK004,VY1234,Vueling,BCN,LHR,2026-11-11,540,open,Spain strike,EC261\n";
        $csv .= "bad,row,with,wrong,column,count\n";

        $service = new CsvImportService();
        $result = $service->import($csv);

        $this->assertEquals(1, $result['imported']);
        $this->assertNotEmpty($result['errors']);
    }
}
