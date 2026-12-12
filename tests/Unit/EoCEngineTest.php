<?php

namespace Tests\Unit;

use App\Services\EoC\EoCEngine;
use PHPUnit\Framework\TestCase;

class EoCEngineTest extends TestCase
{
    private EoCEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new EoCEngine();
    }

    public function test_bcn_lhr_spain_strike_rejects(): void
    {
        $leg = [
            'dep_airport' => 'BCN',
            'arr_airport' => 'LHR',
            'dep_date'    => '2026-11-11',
            'dep_time'    => '07:40',
            'arr_time'    => '09:20',
        ];

        $helpers = [
            'ab4' => 'Spain general strike',
            'ab6' => '',
            'ac4' => 'reject',
            'ac6' => '',
        ];

        $result = $this->engine->evaluateLeg($leg, $helpers);

        $this->assertEquals('eoc_confirmed', $result['status']);
        $this->assertEquals('Reject Because BCN airport had an EoC: Spain general strike', $result['message']);
        $this->assertEquals('departure', $result['affected_leg']);
    }

    public function test_clean_route_no_eoc(): void
    {
        $leg = [
            'dep_airport' => 'LCA',
            'arr_airport' => 'SKG',
            'dep_date'    => '2025-01-01',
            'dep_time'    => '08:00',
            'arr_time'    => '10:30',
        ];

        $helpers = [
            'ab4' => '',
            'ab6' => '',
            'ac4' => '',
            'ac6' => '',
        ];

        $result = $this->engine->evaluateLeg($leg, $helpers);

        $this->assertEquals('no_eoc', $result['status']);
        $this->assertEquals('No Extra Ordinary Circumstances', $result['message']);
        $this->assertNull($result['affected_leg']);
    }

    public function test_arrival_airport_eoc_rejects(): void
    {
        $leg = [
            'dep_airport' => 'LHR',
            'arr_airport' => 'MAD',
            'dep_date'    => '2026-11-11',
            'dep_time'    => '10:00',
            'arr_time'    => '13:30',
        ];

        $helpers = [
            'ab4' => '',
            'ab6' => 'Spain general strike',
            'ac4' => '',
            'ac6' => 'reject',
        ];

        $result = $this->engine->evaluateLeg($leg, $helpers);

        $this->assertEquals('eoc_confirmed', $result['status']);
        $this->assertEquals('Reject Because MAD airport had an EoC: Spain general strike', $result['message']);
        $this->assertEquals('arrival', $result['affected_leg']);
    }

    public function test_two_leg_booking_eoc_on_second_leg(): void
    {
        $legs = [
            [
                'dep_airport' => 'LHR',
                'arr_airport' => 'CDG',
                'dep_date'    => '2026-11-11',
                'dep_time'    => '08:00',
                'arr_time'    => '10:00',
            ],
            [
                'dep_airport' => 'CDG',
                'arr_airport' => 'BCN',
                'dep_date'    => '2026-11-11',
                'dep_time'    => '11:00',
                'arr_time'    => '13:00',
            ],
        ];

        $helpersPerLeg = [
            ['ab4' => '', 'ab6' => '', 'ac4' => '', 'ac6' => ''],
            ['ab4' => 'Spain general strike', 'ab6' => '', 'ac4' => 'reject', 'ac6' => ''],
        ];

        $result = $this->engine->evaluateBooking($legs, $helpersPerLeg);

        $this->assertEquals('eoc_confirmed', $result['booking_status']);
        $this->assertEquals('Recommend Closure', $result['recommendation']);
        $this->assertEquals([2], $result['affected_legs']);
    }
}
