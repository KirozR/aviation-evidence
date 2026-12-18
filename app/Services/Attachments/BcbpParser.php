<?php

namespace App\Services\Attachments;

/**
 * IATA Bar Coded Boarding Pass (BCBP) mandatory-segment parser.
 *
 * Field offsets follow the public BCBP field table (end offsets, 1-based):
 * format code, number of legs, passenger name (20), e-ticket indicator,
 * booking/PNR reference (7), origin/destination, operating carrier,
 * flight number, Julian flight date, compartment, seat, check-in
 * sequence. Only the first leg segment is parsed; additional legs in a
 * single multi-leg barcode are left to the vision fallback.
 */
class BcbpParser
{
    /**
     * @return array<string, mixed>|null Parsed leg fields, or null when the
     *                                   string is not a BCBP payload.
     */
    public function parse(string $raw): ?array
    {
        // Trailing padding is common; leading structure is fixed-width.
        $code = rtrim($raw, "\r\n");
        if (strlen($code) < 58 || ! in_array($code[0], ['M', 'S'], true)) {
            return null;
        }

        $field = fn (int $endOffset, int $length) => trim(substr($code, $endOffset - $length, $length));

        $passengerRaw = $field(22, 20);
        $flightRaw = $field(44, 5);
        $julian = $field(47, 3);
        $airline = $field(39, 3);

        $flightNumber = $airline !== '' ? $airline.ltrim($flightRaw, '0') : trim($flightRaw);
        if ($flightNumber === '' || $flightNumber === '0') {
            $flightNumber = trim($flightRaw);
        }

        $legsCount = $field(2, 1);

        return [
            'passenger_name' => $passengerRaw !== '' ? $passengerRaw : null,
            'booking_ref' => ($pnr = $field(30, 7)) !== '' ? $pnr : null,
            'dep_airport' => ($v = $field(33, 3)) !== '' ? $v : null,
            'arr_airport' => ($v = $field(36, 3)) !== '' ? $v : null,
            'airline_code' => $airline !== '' ? $airline : null,
            'flight_number' => $flightNumber !== '' ? $flightNumber : null,
            'flight_date_julian' => ctype_digit($julian) ? (int) $julian : null,
            'seat' => ($v = $field(52, 4)) !== '' ? $v : null,
            'checkin_sequence' => ($v = $field(57, 5)) !== '' ? $v : null,
            'e_ticket_indicator' => $field(23, 1),
            'legs_encoded' => ctype_digit($legsCount) ? (int) $legsCount : null,
        ];
    }
}
