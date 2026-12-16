<?php

namespace App\Traits;

/**
 * Shared date parsing functionality for controllers.
 * Handles European DD/MM/YYYY and DD-MM-YYYY formats.
 */
trait DateParsing
{
    /**
     * Parse flexible date formats (DD/MM/YYYY, DD-MM-YYYY, or YYYY-MM-DD).
     * Returns a Y-m-d string, or null when the value is not a real date.
     */
    protected function parseFlexDate(string $value): ?string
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

    /**
     * Parse date for search purposes (accepts DD/MM/YYYY and YYYY-MM-DD).
     * Returns a Y-m-d string, or null when the value is not a real date.
     */
    protected function parseDate(string $value): ?string
    {
        return $this->parseFlexDate($value);
    }
}