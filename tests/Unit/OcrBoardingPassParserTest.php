<?php

namespace Tests\Unit;

use App\Services\Attachments\OcrBoardingPassParser;
use Tests\TestCase;

class OcrBoardingPassParserTest extends TestCase
{
    public function test_parses_clearly_labelled_printed_fields(): void
    {
        $leg = app(OcrBoardingPassParser::class)->parse(
            'Passenger: Alex Example Flight: BA2490 From: LHR To: FCO Date: 17 Feb 2026 Seat: 12A Booking ref: XK7P2Q'
        );

        $this->assertSame('Alex Example', $leg['passenger_name']);
        $this->assertSame('BA2490', $leg['flight_number']);
        $this->assertSame('LHR', $leg['dep_airport']);
        $this->assertSame('FCO', $leg['arr_airport']);
        $this->assertSame('2026-02-17', $leg['dep_date']);
        $this->assertSame('12A', $leg['seat']);
        $this->assertSame('XK7P2Q', $leg['booking_ref']);
        $this->assertSame('ocr', $leg['sources']['flight_number']);
        $this->assertTrue($leg['needs_review']);
        $this->assertSame('low', $leg['confidence']);
    }

    public function test_yearless_date_stays_as_printed_text_only(): void
    {
        $leg = app(OcrBoardingPassParser::class)->parse('Flight BA2490 LHR -> FCO Date: 01 Jul');

        $this->assertSame('BA2490', $leg['flight_number']);
        $this->assertSame('LHR', $leg['dep_airport']);
        $this->assertSame('FCO', $leg['arr_airport']);
        $this->assertNull($leg['dep_date']);
        $this->assertSame('01 Jul', $leg['dep_date_text']);
    }

    public function test_missing_fields_are_never_invented(): void
    {
        $leg = app(OcrBoardingPassParser::class)->parse('Some random text without any boarding pass fields 12345');

        $this->assertNull($leg['passenger_name']);
        $this->assertNull($leg['flight_number']);
        $this->assertNull($leg['dep_airport']);
        $this->assertNull($leg['arr_airport']);
        $this->assertNull($leg['dep_date']);
        $this->assertNull($leg['booking_ref']);
        $this->assertSame([], $leg['sources']);
    }
}
