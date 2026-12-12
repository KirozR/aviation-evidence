<?php

namespace App\Services\Claims;

use App\Models\Claim;
use App\Models\ClaimLeg;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CsvImportService
{
    /**
     * Import claims from CSV data.
     *
     * Expected columns (flexible mapping):
     * internal_id, booking_ref, flight_number, airline, dep_airport, arr_airport,
     * dep_date, dep_time, arr_time, delay_minutes, status, refusal_reason,
     * jurisdiction, claim_type, assigned_to, assessor_notes
     *
     * Multiple legs for the same booking_ref are grouped automatically.
     *
     * @return array ['imported' => int, 'skipped' => int, 'errors' => array]
     */
    public function import(string $csvContent): array
    {
        $lines = array_filter(explode("\n", trim($csvContent)));
        if (count($lines) < 2) {
            return ['imported' => 0, 'skipped' => 0, 'errors' => ['CSV must have a header row and at least one data row.']];
        }

        $header = str_getcsv(array_shift($lines));
        $header = array_map('trim', $header);
        $header = array_map('strtolower', $header);

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $grouped = [];

        foreach ($lines as $lineNum => $line) {
            $row = str_getcsv($line);
            if (count($row) !== count($header)) {
                $errors[] = "Row " . ($lineNum + 2) . ": column count mismatch.";
                continue;
            }

            $data = array_combine($header, $row);
            $data = array_map('trim', $data);

            $bookingRef = $data['booking_ref'] ?? $data['internal_id'] ?? null;
            if (!$bookingRef) {
                $errors[] = "Row " . ($lineNum + 2) . ": missing booking_ref or internal_id.";
                continue;
            }

            $grouped[$bookingRef][] = $data;
        }

        foreach ($grouped as $bookingRef => $rows) {
            try {
                DB::transaction(function () use ($bookingRef, $rows, &$imported, &$skipped) {
                    $first = $rows[0];
                    $internalId = $first['internal_id'] ?? $bookingRef;

                    // Idempotent: skip if already exists
                    if (Claim::where('internal_id', $internalId)->exists()) {
                        $skipped++;
                        return;
                    }

                    $claim = Claim::create([
                        'internal_id'     => $internalId,
                        'booking_ref'     => $bookingRef,
                        'status'          => $first['status'] ?? 'open',
                        'refusal_reason'  => $first['refusal_reason'] ?? null,
                        'jurisdiction'    => strtoupper($first['jurisdiction'] ?? 'EC261'),
                        'claim_type'      => $first['claim_type'] ?? 'delay',
                        'assessor_notes'  => $first['assessor_notes'] ?? null,
                        'assigned_to'     => !empty($first['assigned_to']) ? $first['assigned_to'] : null,
                    ]);

                    foreach ($rows as $i => $row) {
                        ClaimLeg::create([
                            'claim_id'       => $claim->id,
                            'leg_order'      => $i + 1,
                            'flight_number'  => $row['flight_number'] ?? '',
                            'airline_name'   => $row['airline'] ?? $row['airline_name'] ?? null,
                            'dep_airport'    => strtoupper($row['dep_airport'] ?? ''),
                            'arr_airport'    => strtoupper($row['arr_airport'] ?? ''),
                            'dep_date'       => $row['dep_date'] ?? now()->format('Y-m-d'),
                            'dep_time'       => $row['dep_time'] ?? null,
                            'arr_time'       => $row['arr_time'] ?? null,
                            'delay_minutes'  => isset($row['delay_minutes']) ? (int) $row['delay_minutes'] : null,
                            'actual_status'  => $row['actual_status'] ?? null,
                        ]);
                    }

                    $imported++;
                });
            } catch (\Exception $e) {
                $errors[] = "Booking {$bookingRef}: " . $e->getMessage();
            }
        }

        \App\Models\AuditLog::record('import_claims', 'Claim', null, [
            'imported' => $imported,
            'skipped'  => $skipped,
            'errors'   => count($errors),
        ]);

        return [
            'imported' => $imported,
            'skipped'  => $skipped,
            'errors'   => $errors,
        ];
    }
}
