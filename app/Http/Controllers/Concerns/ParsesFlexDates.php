<?php

namespace App\Http\Controllers\Concerns;

/**
 * Shared flexible date parsing for controllers: accepts European
 * DD/MM/YYYY and DD-MM-YYYY (as typed by assessors) plus ISO
 * YYYY-MM-DD (for shared links). Returns Y-m-d or null when the
 * value is not a real calendar date.
 */
trait ParsesFlexDates
{
    private function parseFlexDate(string $value): ?string
    {
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3])
                ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1])
                : null;
        }

        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                ? sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3])
                : null;
        }

        return null;
    }
}
