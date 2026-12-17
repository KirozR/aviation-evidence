<?php

namespace App\Services\EoC;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Models\TrustedDomain;

/**
 * Imports EoC events from a CSV file (the format users gather manually
 * from checked sources). Expected columns (header row required):
 *
 *   event_type*, description, start_date*, end_date,
 *   airport_code, airline_code, country_code,
 *   scope, source_url, source_name, grade, is_verified
 *
 * Dates may be YYYY-MM-DD or DD/MM/YYYY. Airport/airline/country codes
 * are resolved against the seeded reference data; unknown codes are
 * reported per-row. Rows are deduplicated on
 * (event_type, start_date, airport, airline, country, source_url).
 */
class EocCsvImportService
{
    /**
     * @return array{imported: int, updated: int, skipped: int, errors: list<string>}
     */
    public function import(string $csvContent): array
    {
        $lines = array_values(array_filter(array_map('rtrim', explode("\n", str_replace("\r\n", "\n", trim($csvContent))))));
        if (count($lines) < 2) {
            return ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => ['CSV must have a header row and at least one data row.']];
        }

        $header = array_map(fn ($h) => strtolower(trim($h)), str_getcsv(array_shift($lines)));
        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach ($lines as $i => $line) {
            $rowNum = $i + 2;
            $row = str_getcsv($line);
            if (count($row) !== count($header)) {
                $errors[] = "Row {$rowNum}: column count mismatch.";

                continue;
            }

            $data = array_map('trim', array_combine($header, $row));
            $eventType = $data['event_type'] ?? '';
            $startDate = $this->parseDate($data['start_date'] ?? '');

            if ($eventType === '') {
                $errors[] = "Row {$rowNum}: missing event_type.";

                continue;
            }
            if ($startDate === null) {
                $errors[] = "Row {$rowNum}: invalid start_date (use YYYY-MM-DD or DD/MM/YYYY).";

                continue;
            }

            $airport = null;
            if (! empty($data['airport_code'] ?? '')) {
                $airport = Airport::where('iata_code', strtoupper($data['airport_code']))->first();
                if (! $airport) {
                    $errors[] = "Row {$rowNum}: unknown airport_code '{$data['airport_code']}'.";

                    continue;
                }
            }

            $airline = null;
            if (! empty($data['airline_code'] ?? '')) {
                $airline = Airline::where('iata_code', strtoupper($data['airline_code']))->first();
                if (! $airline) {
                    $errors[] = "Row {$rowNum}: unknown airline_code '{$data['airline_code']}'.";

                    continue;
                }
            }

            $country = null;
            if (! empty($data['country_code'] ?? '')) {
                $country = Country::where('code', strtoupper($data['country_code']))->first();
                if (! $country) {
                    $errors[] = "Row {$rowNum}: unknown country_code '{$data['country_code']}'.";

                    continue;
                }
            }

            $sourceUrl = $data['source_url'] ?? '';

            $scope = $data['scope'] ?? '';
            if (! in_array($scope, ['airport', 'country', 'airline', 'global'], true)) {
                $scope = $airport ? 'airport' : ($airline ? 'airline' : ($country ? 'country' : 'global'));
            }

            $grade = $data['grade'] ?? '';
            if (! in_array($grade, ['official_record', 'reputable_reporting', 'unverified_lead'], true)) {
                // Missing/invalid grades never default to reputable: a URL
                // alone is not evidence of publisher quality.
                $grade = 'unverified_lead';
            }

            $isVerified = in_array(strtolower($data['is_verified'] ?? ''), ['1', 'true', 'yes', 'y'], true);

            // Dedupe on the event itself (not the source URL): a repeat row
            // enriches the existing event with any newly supplied link,
            // grade upgrade or verification instead of being dropped.
            $existing = EocEvent::where('event_type', $eventType)
                ->whereDate('start_date', $startDate)
                ->when($airport, fn ($q) => $q->where('airport_id', $airport->id), fn ($q) => $q->whereNull('airport_id'))
                ->when($airline, fn ($q) => $q->where('airline_id', $airline->id), fn ($q) => $q->whereNull('airline_id'))
                ->when($country, fn ($q) => $q->where('country_id', $country->id), fn ($q) => $q->whereNull('country_id'))
                ->first();

            if ($existing) {
                $updates = [];
                if ($sourceUrl !== '' && $existing->source_url !== $sourceUrl) {
                    $updates['source_url'] = $sourceUrl;
                }
                if (($data['source_name'] ?? '') !== '' && $existing->source_url === null && isset($updates['source_url'])) {
                    $updates['source_name'] = $data['source_name'];
                } elseif (($data['source_name'] ?? '') !== '' && empty($existing->source_name) && $sourceUrl !== '') {
                    $updates['source_name'] = $data['source_name'];
                }
                $gradeRank = ['unverified_lead' => 0, 'reputable_reporting' => 1, 'official_record' => 2];
                if (($gradeRank[$grade] ?? 0) > ($gradeRank[$existing->grade] ?? 0)) {
                    $updates['grade'] = $grade;
                }
                if ($isVerified && ! $existing->is_verified) {
                    $updates['is_verified'] = true;
                }

                if ($updates !== []) {
                    $existing->update($updates);
                    $updated++;
                    $this->learnDomain($sourceUrl, $grade, $isVerified);
                } else {
                    $skipped++;
                }

                continue;
            }

            EocEvent::create([
                'event_type' => $eventType,
                'description' => $data['description'] ?? null,
                'start_date' => $startDate,
                'end_date' => $this->parseDate($data['end_date'] ?? ''),
                'airport_id' => $airport?->id,
                'airline_id' => $airline?->id,
                'country_id' => $country?->id,
                'scope' => $scope,
                'source_url' => $sourceUrl !== '' ? $sourceUrl : null,
                'source_name' => $data['source_name'] ?? null,
                'grade' => $grade,
                'is_verified' => $isVerified,
            ]);
            $imported++;
            $this->learnDomain($sourceUrl, $grade, $isVerified);
        }

        return ['imported' => $imported, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Learn: publishers behind verified, non-lead imports become trusted
     * sources for future Live Event Searches.
     */
    private function learnDomain(string $sourceUrl, string $grade, bool $isVerified = false): void
    {
        if ($sourceUrl === '' || $grade === 'unverified_lead' || ! $isVerified) {
            return;
        }

        $host = parse_url($sourceUrl, PHP_URL_HOST) ?: '';
        TrustedDomain::register(
            $host,
            $grade === 'official_record' ? 'Official' : 'Reputable',
            'EoC CSV import'
        );
    }

    private function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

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
