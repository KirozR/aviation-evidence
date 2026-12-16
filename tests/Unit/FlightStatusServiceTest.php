<?php

namespace Tests\Unit;

use App\Services\Search\FlightStatusService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FlightStatusServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_missing_key_returns_unavailable_without_fabricated_data(): void
    {
        config([
            'services.aviationstack.key' => '',
            'services.aviationstack.base_url' => 'http://api.aviationstack.com/v1',
        ]);

        Http::fake();

        $result = app(FlightStatusService::class)->checkFlight('XX100', '2026-02-17', 'AAA', 'BBB');

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame('not_verified', $result['verification']);
        $this->assertFalse($result['is_disrupted']);
        $this->assertNull($result['delay_minutes']);
        $this->assertNull($result['scheduled_departure']);
        $this->assertNull($result['actual_departure']);
        $this->assertNull($result['scheduled_arrival']);
        $this->assertNull($result['actual_arrival']);
        $this->assertSame('unavailable', $result['source']);
        $this->assertStringContainsString('not configured', $result['reason']);

        Http::assertNothingSent();
    }

    public function test_api_failure_returns_unavailable_not_simulated_delay(): void
    {
        config([
            'services.aviationstack.key' => 'test-aviationstack-key',
            'services.aviationstack.base_url' => 'http://api.aviationstack.com/v1',
        ]);

        Http::fake([
            'api.aviationstack.com/v1*' => Http::response(['error' => 'upstream down'], 500),
        ]);

        $result = app(FlightStatusService::class)->checkFlight('XX101', '2026-02-17', 'AAA', 'BBB');

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame('not_verified', $result['verification']);
        $this->assertNull($result['delay_minutes']);
        $this->assertNull($result['scheduled_departure']);
    }

    public function test_verified_delayed_flight_is_reported_from_api_data(): void
    {
        config([
            'services.aviationstack.key' => 'test-aviationstack-key',
            'services.aviationstack.base_url' => 'http://api.aviationstack.com/v1',
        ]);

        Http::fake([
            'api.aviationstack.com/v1*' => Http::response([
                'data' => [[
                    'flight_status' => 'delayed',
                    'delay' => 95,
                    'departure' => [
                        'airport' => 'Alpha Airport',
                        'scheduled' => '2026-02-17T10:00:00+00:00',
                        'actual' => '2026-02-17T11:35:00+00:00',
                    ],
                    'arrival' => [
                        'airport' => 'Beta Airport',
                        'scheduled' => '2026-02-17T13:00:00+00:00',
                        'actual' => '2026-02-17T14:35:00+00:00',
                    ],
                    'airline' => ['name' => 'Example Air'],
                    'flight_number' => 'XX102',
                ]],
            ], 200),
        ]);

        $result = app(FlightStatusService::class)->checkFlight('XX102', '2026-02-17', 'AAA', 'BBB');

        $this->assertSame('verified', $result['verification']);
        $this->assertSame('delayed', $result['status']);
        $this->assertTrue($result['is_disrupted']);
        $this->assertSame(95, $result['delay_minutes']);
    }

    public function test_check_claim_legs_propagates_unavailable_status_and_null_delay(): void
    {
        config([
            'services.aviationstack.key' => '',
            'services.aviationstack.base_url' => 'http://api.aviationstack.com/v1',
        ]);

        Http::fake();

        $results = app(FlightStatusService::class)->checkClaimLegs([
            [
                'flight_number' => 'XX103',
                'dep_date' => '2026-02-17',
                'dep_airport' => 'AAA',
                'arr_airport' => 'BBB',
                'leg_order' => 1,
            ],
        ]);

        $this->assertSame('unavailable', $results[0]['status']);
        $this->assertNull($results[0]['delay_minutes']);
        $this->assertFalse($results[0]['disruption']);
    }
}
