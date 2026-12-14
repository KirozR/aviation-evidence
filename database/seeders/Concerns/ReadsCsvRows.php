<?php

namespace Database\Seeders\Concerns;

/**
 * Shared CSV row reader for seeders: yields each data row as an
 * associative array keyed by the (trimmed) header names, skipping
 * rows whose column count does not match the header.
 */
trait ReadsCsvRows
{
    /**
     * @return iterable<array<string, string>>
     */
    private function rows(string $path): iterable
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle, 0, ',', '"', '\\');
        while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (count($values) !== count($header)) {
                continue;
            }
            yield array_combine($header, array_map(static fn ($v) => trim((string) $v), $values));
        }
        fclose($handle);
    }
}
