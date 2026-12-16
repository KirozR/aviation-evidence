<?php

namespace App\Services\Attachments;

use Carbon\Carbon;

/**
 * Conservative field parser for clean printed boarding-pass OCR text.
 *
 * Only clearly labelled or unambiguous fields are extracted; anything not
 * printed stays null. Every extracted leg is marked low-confidence and
 * needs-review so a human confirms values before applying them (the
 * existing apply flow), and BCBP barcode values always win upstream in
 * BoardingPassExtractor::mergeLegs().
 */
class OcrBoardingPassParser
{
    /**
     * @return array<string, mixed> Single leg in the extractor leg shape,
     *                              with per-field `sources` set to "ocr"
     */
    public function parse(string $text): array
    {
        $flat = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        $leg = [
            'passenger_name' => $this->passengerName($flat),
            'booking_ref' => $this->labelledCode($flat, '/\b(?:booking(?:\s+ref(?:erence)?)?|pnr|reservation(?:\s+code)?)\s*[:#]?\s*([A-Za-z0-9]{5,8})\b/i'),
            'e_ticket_number' => $this->labelledCode($flat, '/\be-?ticket(?:\s+(?:no|number|ref(?:erence)?))?\s*[:#]?\s*(\d{3}[- ]?\d{7,10}|\d{10,16})\b/i'),
            'flight_number' => $this->flightNumber($flat),
            'dep_airport' => null,
            'arr_airport' => null,
            'dep_date' => null,
            'dep_date_text' => null,
            'dep_time' => null,
            'seat' => $this->labelledCode($flat, '/\bseat\s*[:#]?\s*([0-9]{1,3}[A-Za-z]?)\b/i'),
        ];

        [$leg['dep_airport'], $leg['arr_airport']] = $this->airports($flat);
        [$leg['dep_date'], $leg['dep_date_text']] = $this->date($flat);
        $leg['dep_time'] = $this->time($flat);

        $sources = [];
        foreach ($leg as $field => $value) {
            if ($value !== null && $value !== '') {
                $sources[$field] = 'ocr';
            }
        }
        $leg['sources'] = $sources;
        $leg['needs_review'] = true;
        $leg['confidence'] = 'low';

        return $leg;
    }

    private function passengerName(string $text): ?string
    {
        $patterns = [
            '/\bpassenger(?:\s+name)?\s*[:\-]\s*([A-Za-z][A-Za-z\'’.\-]*(?:\s+[A-Za-z][A-Za-z\'’.\-]*){0,3})/i',
            '/\bpassenger(?:\s+name)?\s+([A-Z][A-Z\'.\-]*(?:\s+[A-Z][A-Za-z\'.\-]*){1,3})\b/',
            '/\bname\s*[:\-]\s*([A-Za-z][A-Za-z\'’.\-]*(?:\s+[A-Za-z][A-Za-z\'’.\-]*){0,3})/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                $candidate = trim(preg_replace('/\s+/', ' ', $m[1]) ?? '');
                $candidate = trim(preg_split('/\s+(?:flight|from|to|date|seat|booking|gate|class)\b/i', $candidate)[0]);
                $candidate = trim($candidate, " \t-:");
                if (strlen($candidate) >= 3 && preg_match('/\b(flight|airport|date|seat|booking|gate|class)\b/i', $candidate) !== 1) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function flightNumber(string $text): ?string
    {
        if (preg_match('/\b(?:flight(?:\s+(?:no|number))?|fl)\s*[:#]?\s*([A-Z]{1,3})\s?(\d{3,4})\b/i', $text, $m) === 1) {
            return strtoupper($m[1].$m[2]);
        }

        if (preg_match('/\b([A-Z]{2,3})(\d{3,4})\b/', $text, $m) === 1) {
            return $m[1].$m[2];
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function airports(string $text): array
    {
        $dep = $this->labelledCode($text, '/\b(?:from|departure(?:\s+airport)?)\s*[:\-]?\s*([A-Z]{3})\b/i');
        $arr = $this->labelledCode($text, '/\b(?:to|arrival(?:\s+airport)?)\s*[:\-]?\s*([A-Z]{3})\b/i');

        if (($dep === null || $arr === null)
            && preg_match('/\b([A-Z]{3})\s*(?:→|->|=>)\s*([A-Z]{3})\b/', $text, $m) === 1) {
            $dep ??= $m[1];
            $arr ??= $m[2];
        }

        return [$dep !== null ? strtoupper($dep) : null, $arr !== null ? strtoupper($arr) : null];
    }

    /**
     * @return array{0: ?string, 1: ?string} [ISO date, printed date text]
     */
    private function date(string $text): array
    {
        $segment = $text;
        if (preg_match('/\b(?:departure\s+)?date\s*[:\-]\s*([^\n]{4,40})/i', $text, $m) === 1) {
            $segment = $m[1];
        }

        $isoPatterns = [
            '/\b(\d{4}-\d{2}-\d{2})\b/',
            '/\b(\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{4})\b/i',
            '/\b((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:st|nd|rd|th)?[,\s]+\d{4})\b/i',
            '/\b(\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{4})\b/',
        ];

        foreach ($isoPatterns as $pattern) {
            if (preg_match($pattern, $segment, $m) === 1) {
                $parsed = $this->parseDate($m[1]);
                if ($parsed !== null) {
                    return [$parsed, null];
                }
            }
        }

        if (preg_match('/\b(\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*)\b/i', $segment, $m) === 1) {
            return [null, trim($m[1])];
        }

        if (preg_match('/\b((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:st|nd|rd|th)?)\b/i', $segment, $m) === 1) {
            return [null, trim($m[1])];
        }

        return [null, null];
    }

    private function parseDate(string $value): ?string
    {
        $value = trim((string) preg_replace('/(\d)(st|nd|rd|th)\b/i', '$1', $value));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $parsed = Carbon::createFromFormat('Y-m-d', $value);

            return $parsed !== false ? $parsed->format('Y-m-d') : null;
        }

        if (preg_match('/^\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{4}$/', $value) === 1) {
            $normalized = str_replace(['.', '-'], '/', $value);
            $parsed = Carbon::createFromFormat('d/m/Y', $normalized);

            return $parsed !== false ? $parsed->format('Y-m-d') : null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function time(string $text): ?string
    {
        $candidates = [];
        if (preg_match('/\b(?:departure\s+)?time\s*[:\-]?\s*(\d{1,2}:\d{2})\b/i', $text, $m) === 1) {
            $candidates[] = $m[1];
        }
        if (preg_match('/\b(\d{1,2}:\d{2})\b/', $text, $m) === 1) {
            $candidates[] = $m[1];
        }

        foreach ($candidates as $candidate) {
            [$hour, $minute] = array_map('intval', explode(':', $candidate));
            if ($hour <= 23 && $minute <= 59) {
                return sprintf('%02d:%02d', $hour, $minute);
            }
        }

        return null;
    }

    private function labelledCode(string $text, string $pattern): ?string
    {
        return preg_match($pattern, $text, $m) === 1 ? trim($m[1]) : null;
    }
}
