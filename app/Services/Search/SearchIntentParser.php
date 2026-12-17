<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use Carbon\Carbon;

/**
 * Deterministic natural-language question parser for Live Search.
 *
 * No AI is involved: airports/countries are resolved against the database,
 * dates are parsed with an explicit ambiguity flag (never guessed), event
 * types map onto the existing categories, and scope questions ("any other
 * airport", "nationwide", "whole country") are detected. Anything that
 * cannot be resolved produces a clarification instead of a search.
 */
class SearchIntentParser
{
    /**
     * Month names (normalized to ASCII) mapped to numbers.
     *
     * @var array<string, int>
     */
    private const Months = [
        'january' => 1, 'jan' => 1,
        'february' => 2, 'feb' => 2,
        'march' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'may' => 5,
        'june' => 6, 'jun' => 6,
        'july' => 7, 'jul' => 7,
        'august' => 8, 'aug' => 8,
        'september' => 9, 'sept' => 9, 'sep' => 9,
        'october' => 10, 'oct' => 10,
        'november' => 11, 'nov' => 11,
        'december' => 12, 'dec' => 12,
    ];

    private const MonthPattern = '(?:January|February|March|April|May|June|July|August|September|October|November|December|Sept|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Oct|Nov|Dec)';

    /**
     * Uppercase 3-letter acronyms that are not airport references even when
     * they happen to exist as IATA codes (ATC is Arthur's Town Airport).
     *
     * @var list<string>
     */
    private const NonAirportAcronyms = ['atc', 'gmt', 'utc', 'gdp', 'ceo', 'cfo', 'api', 'url', 'pdf', 'faq', 'vip', 'sos', 'rip', 'eta', 'usa', 'uae'];

    /**
     * Month/weekday abbreviations that are also valid IATA codes (MAR, AUG,
     * DEC, JAN, JUL, NOV, SAT, SUN...); only accepted when followed by "airport".
     *
     * @var list<string>
     */
    private const CalendarWords = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * Ordinary English words that exist as IATA codes (CAN, FOR, THE, ...);
     * never treated as an airport code unless followed by "airport".
     *
     * @var list<string>
     */
    private const CommonWords = [
        'the', 'and', 'for', 'was', 'are', 'did', 'has', 'can', 'but', 'not',
        'all', 'any', 'one', 'two', 'new', 'say', 'who', 'how', 'why', 'our',
        'its', 'her', 'she', 'him', 'his', 'you', 'let', 'run', 'set', 'sit',
        'win', 'add', 'die', 'get', 'got', 'now', 'out', 'off', 'use', 'see',
        'way', 'day', 'man', 'men', 'own', 'same', 'also', 'into', 'over',
        'only', 'just', 'like', 'some', 'such', 'than', 'that', 'them', 'then',
        'they', 'this', 'were', 'what', 'when', 'will', 'with', 'there',
        'their', 'about', 'after', 'before', 'could', 'other', 'these',
        'those', 'where', 'which', 'while', 'whom', 'been', 'being', 'having',
        'doing', 'might', 'must', 'shall', 'should', 'yes', 'yet', 'too',
        'per', 'via', 'etc', 'end', 'far', 'low', 'big', 'old', 'few', 'bad',
    ];

    /**
     * Words too generic to identify an airport name or city on their own.
     *
     * @var list<string>
     */
    private const GenericTokens = [
        'airport', 'airports', 'international', 'intl', 'regional', 'national',
        'municipal', 'main', 'central', 'field', 'airfield', 'airbase', 'base',
        'the', 'of', 'and', 'at', 'on', 'by', 'for', 'to', 'from', 'de', 'del',
        'la', 'le', 'les', 'du', 'des', 'da', 'do', 'dos', 'das', 'di', 'van',
        'von', 'den', 'der', 'el', 'al', 'an', 'am', 'im', 'in', 'zu', 'zur',
        'zum', 'sur', 'sous', 'saint', 'st', 'santa', 'san', 'santo', 'fort',
        'port', 'east', 'west', 'north', 'south', 'new', 'old', 'city', 'town',
        'county', 'las', 'los', 'aux', 'au', 'en',
    ];

    /**
     * Common safe country aliases/adjectives (never ambiguous words like "us").
     *
     * @var array<string, string>
     */
    private const CountryAliases = [
        'uk' => 'GB', 'u.k.' => 'GB', 'britain' => 'GB', 'great britain' => 'GB', 'british' => 'GB',
        'usa' => 'US', 'u.s.a.' => 'US', 'u.s.' => 'US', 'american' => 'US',
        'uae' => 'AE', 'u.a.e.' => 'AE',
        'holland' => 'NL', 'dutch' => 'NL',
        'german' => 'DE', 'french' => 'FR', 'spanish' => 'ES', 'italian' => 'IT',
        'turkish' => 'TR', 'türkiye' => 'TR', 'turkiye' => 'TR',
    ];

    /**
     * @param  array<string, mixed>  $confirmations  ['date_from' => 'Y-m-d', 'date_to' => 'Y-m-d', 'airport' => 'IATA']
     */
    public function parse(string $question, array $confirmations = []): SearchIntent
    {
        $raw = trim((string) (preg_replace('/\s+/u', ' ', $question) ?? $question));
        if ($raw === '') {
            return new SearchIntent(
                question: '',
                clarifications: ['Ask a question about an airport or country, for example: "Did AMS have a strike on 5 June 2026?"'],
            );
        }

        $text = $this->normalizeText($raw);
        $assumptions = [];
        $clarifications = [];
        $pending = [];

        // Dates first: everything else ignores date numbers.
        $dates = $this->parseDates($text, $confirmations);
        $assumptions = array_merge($assumptions, $dates['assumptions']);
        $clarifications = array_merge($clarifications, $dates['clarifications']);
        if ($dates['ambiguous']) {
            $pending['date'] = ['input' => $dates['input'], 'options' => $dates['options']];
        }

        $eventTypes = $this->eventTypes($text);
        $scopeQuestion = $this->scopeQuestion($text);

        $countries = $this->matchCountries($text);
        if (! empty($confirmations['country'])) {
            $confirmedCode = strtoupper(trim((string) $confirmations['country']));
            $confirmedCountry = Country::where('code', $confirmedCode)->first(['code', 'name']);
            if ($confirmedCountry !== null) {
                $countries = [[
                    'code' => $confirmedCountry->code,
                    'name' => $confirmedCountry->name,
                    'pos' => 0,
                ]];
            }
        }

        $airportResult = $this->matchAirports($text, $confirmations);
        $airports = $airportResult['airports'];
        $airportAmbiguous = $airportResult['ambiguous'];
        $airportOptions = $airportResult['options'];
        $unknownCode = $airportResult['unknown_code'];
        $airportQuery = $airportResult['query'];

        if ($unknownCode !== null) {
            $clarifications[] = "I couldn't find airport code {$unknownCode} in the airport database. Check the code, or use an airport name or city.";
            $pending['unknown_code'] = $unknownCode;
        } elseif ($airportAmbiguous) {
            $clarifications[] = "I found more than one airport for \"{$airportQuery}\". Which one did you mean?";
            $pending['airports'] = ['query' => $airportQuery, 'options' => $airportOptions];
        }

        // Resolve country context. A resolved airport's own country wins;
        // a question with no airport is a country-only search.
        $countryCode = null;
        $countryName = null;
        if ($airports !== []) {
            $primary = $airports[0];
            $countryCode = $primary['countryCode'];
            $countryName = $primary['countryName'];
            if ($countries !== []) {
                $mentioned = array_map(fn ($c) => $c['code'], $countries);
                if (! in_array($countryCode, $mentioned, true)) {
                    $assumptions[] = "{$primary['iata']} is in {$countryName}, not in the mentioned ".implode('/', array_map(fn ($c) => $c['name'], $countries)).'.';
                }
            }
        } elseif (! $airportAmbiguous && $unknownCode === null) {
            if (count($countries) === 1) {
                $countryCode = $countries[0]['code'];
                $countryName = $countries[0]['name'];
            } elseif (count($countries) > 1) {
                $clarifications[] = 'I found more than one country in the question ('.implode(', ', array_map(fn ($c) => $c['name'], $countries)).'). Which one did you mean?';
                $pending['countries'] = ['options' => $countries];
            } else {
                $clarifications[] = 'Tell me which airport or country you mean — for example an IATA code (AMS), an airport name or city, or a country name.';
            }
        }

        if ($dates['dateFrom'] === null && ! $dates['ambiguous'] && $dates['clarifications'] === []) {
            $assumptions[] = 'No date found in the question — searching recent coverage.';
        }

        return new SearchIntent(
            question: $raw,
            airports: $airports,
            countryCode: $countryCode,
            countryName: $countryName,
            dateFrom: $dates['dateFrom'],
            dateTo: $dates['dateTo'],
            dateAmbiguous: $dates['ambiguous'],
            dateOptions: $dates['options'],
            eventTypes: $eventTypes,
            scopeQuestion: $scopeQuestion,
            assumptions: array_values(array_unique($assumptions)),
            clarifications: array_values(array_unique($clarifications)),
            pending: $pending,
        );
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\u{2013}", "\u{2014}", "\u{2212}", "\u{00A0}"], ['-', '-', '-', ' '], $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    private function collapseSpaces(string $text): string
    {
        return trim((string) (preg_replace('/\s+/u', ' ', $text) ?? $text));
    }

    /**
     * @return list<string>
     */
    public function eventTypes(string $text): array
    {
        $patterns = [
            'strike' => '/\b(strikes?|striking|walkouts?|industrial action|labou?r action)\b/i',
            'atc' => '/\b(atc|air traffic control|air traffic|airspace)\b/i',
            'weather' => '/\b(weather|storms?|stormy|snow\w*|fog\w*|flood\w*|hurricane\w*|thunderstorms?|typhoon\w*|strong winds?)\b/i',
            'closure' => '/\b(closure\w*|clos(e|ed|es)|shut(?:down)?|ground stops?|halt(?:ed)?|suspend\w*)\b/i',
            'security' => '/\b(security|drones?|evacuat\w*|bomb\w*|threats?)\b/i',
            'political' => '/\b(political|unrest|protests?|demonstrations?|riots?|civil disorder)\b/i',
            'technical' => '/\b(technical|system outages?|equipment failures?|bird strikes?|radar|power outages?|it outages?|cyber\w*)\b/i',
            'disruption' => '/\b(disrupt\w*|cancellations?|cancelled|canceled|delays?|delayed|grounded)\b/i',
        ];

        $found = [];
        foreach ($patterns as $name => $regex) {
            if (preg_match($regex, $text)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    public function scopeQuestion(string $text): ?string
    {
        if (preg_match('/\b(?:any\s+)?other\s+airports?\b|\banother\s+airport\b|\belsewhere\s+in\s+(?:the\s+)?country\b/i', $text)) {
            return 'other_airports';
        }
        if (preg_match('/\bwhole\s+country\b|\bentire\s+country\b/i', $text)) {
            return 'whole_country';
        }
        if (preg_match('/\bnation[\s-]?wide\b|\bcountry[\s-]?wide\b|\b(?:across|around|throughout)\s+the\s+country\b|\ball\s+airports\b/i', $text)) {
            return 'nationwide';
        }

        return null;
    }

    /**
     * Parse a date, date range, or report an ambiguity/invalid date.
     *
     * @param  array<string, mixed>  $confirmations
     * @return array{dateFrom: ?string, dateTo: ?string, ambiguous: bool, options: list<array{date_from: string, date_to: string, label: string, convention: string}>, clarifications: list<string>, assumptions: list<string>, input: ?string}
     */
    private function parseDates(string $text, array $confirmations = []): array
    {
        $empty = [
            'dateFrom' => null, 'dateTo' => null, 'ambiguous' => false, 'options' => [],
            'clarifications' => [], 'assumptions' => [], 'input' => null,
        ];

        $M = self::MonthPattern;

        // --- Ranges (checked before single dates) ---
        $range = null;
        $rangeRaw = '';

        // "between 5 and 7 June 2026"
        if (preg_match("/\\bbetween\\s+(\\d{1,2})(?:st|nd|rd|th)?\\s+and\\s+(\\d{1,2})(?:st|nd|rd|th)?\\s+({$M}),?\\s+(\\d{4})\\b/i", $text, $m, PREG_OFFSET_CAPTURE)) {
            $rangeRaw = $m[0][0];
            $iso1 = $this->dayMonthYearIso((int) $m[1][0], $this->monthNumber($m[3][0]), (int) $m[4][0]);
            $iso2 = $this->dayMonthYearIso((int) $m[2][0], $this->monthNumber($m[3][0]), (int) $m[4][0]);
            $range = $this->rangeFromIso($iso1, $iso2, $rangeRaw);
        }

        // "5-7 June 2026", "5 to 7 June 2026"
        if ($range === null && preg_match("/\\b(\\d{1,2})(?:st|nd|rd|th)?\\s*(?:-|to|through|until)\\s*(\\d{1,2})(?:st|nd|rd|th)?\\s+({$M}),?\\s+(\\d{4})\\b/i", $text, $m)) {
            $rangeRaw = $m[0];
            $iso1 = $this->dayMonthYearIso((int) $m[1], $this->monthNumber($m[3]), (int) $m[4]);
            $iso2 = $this->dayMonthYearIso((int) $m[2], $this->monthNumber($m[3]), (int) $m[4]);
            $range = $this->rangeFromIso($iso1, $iso2, $rangeRaw);
        }

        // "June 5-7, 2026"
        if ($range === null && preg_match("/\\b({$M})\\s+(\\d{1,2})(?:st|nd|rd|th)?\\s*(?:-|to|through|until)\\s*(\\d{1,2})(?:st|nd|rd|th)?,?\\s+(\\d{4})\\b/i", $text, $m)) {
            $rangeRaw = $m[0];
            $month = $this->monthNumber($m[1]);
            $iso1 = $this->dayMonthYearIso((int) $m[2], $month, (int) $m[4]);
            $iso2 = $this->dayMonthYearIso((int) $m[3], $month, (int) $m[4]);
            $range = $this->rangeFromIso($iso1, $iso2, $rangeRaw);
        }

        // "5 June 2026 to 7 June 2026" / "June 5, 2026 - June 7, 2026"
        if ($range === null) {
            $named = "(?:\\d{1,2}(?:st|nd|rd|th)?\\s+{$M},?\\s+\\d{4}|{$M}\\s+\\d{1,2}(?:st|nd|rd|th)?,?\\s+\\d{4})";
            if (preg_match("/\\b(from\\s+)?({$named})\\s*(?:-|to|through|until)\\s*({$named})\\b/i", $text, $m)) {
                $rangeRaw = $m[0];
                $iso1 = $this->parseSingleNamedDate($m[2]);
                $iso2 = $this->parseSingleNamedDate($m[3]);
                $range = $this->rangeFromIso($iso1, $iso2, $rangeRaw);
            }
        }

        // ISO range "2026-06-05 to 2026-06-07", "2026-06-05/2026-06-07"
        if ($range === null && preg_match('/\b(\d{4}-\d{1,2}-\d{1,2})\s*(?:to|through|until|\s-\s|\/)\s*(\d{4}-\d{1,2}-\d{1,2})\b/i', $text, $m)) {
            $rangeRaw = $m[0];
            $iso1 = $this->parseIsoDateToken($m[1]);
            $iso2 = $this->parseIsoDateToken($m[2]);
            $range = $this->rangeFromIso($iso1, $iso2, $rangeRaw);
        }

        // Numeric range: "05/06/2026 to 07/06/2026", "05-06-2026 - 07-06-2026"
        if ($range === null && preg_match('/\b(\d{1,2}[\/.]\d{1,2}[\/.]\d{4}|\d{1,2}-\d{1,2}-\d{4})\s*(?:\s+to\s+|\s+through\s+|\s+until\s+|\s+-\s+|\s*\/\s*)(\d{1,2}[\/.]\d{1,2}[\/.]\d{4}|\d{1,2}-\d{1,2}-\d{4})\b/i', $text, $m)) {
            $rangeRaw = $m[0];
            $range = $this->parseNumericRange($m[1], $m[2], $rangeRaw);
        }

        if ($range !== null) {
            if (isset($range['error'])) {
                return array_merge($empty, ['clarifications' => [$range['error']], 'input' => $rangeRaw]);
            }
            if ($range['ambiguous']) {
                $options = $range['options'];
                $matched = $this->matchDateConfirmation($confirmations, $options);
                if ($matched !== null) {
                    return array_merge($empty, [
                        'dateFrom' => $matched['date_from'],
                        'dateTo' => $matched['date_to'],
                        'assumptions' => ["Date confirmed as {$matched['label']}."],
                        'input' => $rangeRaw,
                    ]);
                }
                $clarifications = [$this->dateRangeAmbiguityMessage($rangeRaw, $options)];
                if ($this->hasDateConfirmation($confirmations)) {
                    $clarifications[] = 'The selected date reading is not one of the possible options — choose one below.';
                }

                return array_merge($empty, [
                    'ambiguous' => true,
                    'options' => $options,
                    'clarifications' => $clarifications,
                    'input' => $rangeRaw,
                ]);
            }

            return array_merge($empty, [
                'dateFrom' => $range['date_from'],
                'dateTo' => $range['date_to'],
                'assumptions' => $range['assumption'] ? [$range['assumption']] : [],
                'input' => $rangeRaw,
            ]);
        }

        // --- Single dates ---
        $found = [];

        // Named: "5 June 2026"
        if (preg_match("/\\b(\\d{1,2})(?:st|nd|rd|th)?\\s+({$M}),?\\s+(\\d{4})\\b/i", $text, $m, PREG_OFFSET_CAPTURE)) {
            $found[] = ['pos' => $m[0][1], 'raw' => $m[0][0], 'iso' => $this->dayMonthYearIso((int) $m[1][0], $this->monthNumber($m[2][0]), (int) $m[3][0])];
        }

        // Named: "June 5, 2026"
        if (preg_match("/\\b({$M})\\s+(\\d{1,2})(?:st|nd|rd|th)?,?\\s+(\\d{4})\\b/i", $text, $m, PREG_OFFSET_CAPTURE)) {
            $found[] = ['pos' => $m[0][1], 'raw' => $m[0][0], 'iso' => $this->dayMonthYearIso((int) $m[2][0], $this->monthNumber($m[1][0]), (int) $m[3][0])];
        }

        // ISO: "2026-06-05"
        if (preg_match('/\b(\d{4}-\d{1,2}-\d{1,2})\b/', $text, $m, PREG_OFFSET_CAPTURE)) {
            $found[] = ['pos' => $m[0][1], 'raw' => $m[0][0], 'iso' => $this->parseIsoDateToken($m[0][0])];
        }

        // Numeric: "05-06-2026", "05/06/2026", "05.06.2026"
        if (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})\b/', $text, $m, PREG_OFFSET_CAPTURE)) {
            // Skip if this span sits inside an ISO date already matched.
            $alreadyIso = false;
            foreach ($found as $f) {
                if ($f['pos'] === $m[0][1]) {
                    $alreadyIso = true;
                }
            }
            if (! $alreadyIso) {
                $found[] = ['pos' => $m[0][1], 'raw' => $m[0][0], 'numeric' => [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0]]];
            }
        }

        // Drop overlapping matches (e.g. named date inside a longer ISO/number).
        usort($found, fn ($a, $b) => $a['pos'] <=> $b['pos']);
        $distinct = [];
        foreach ($found as $f) {
            $last = end($distinct);
            if ($last !== false && $f['pos'] < $last['pos'] + strlen($last['raw'])) {
                continue;
            }
            $distinct[] = $f;
        }

        if ($distinct === []) {
            return $empty;
        }

        if (count($distinct) > 1) {
            return array_merge($empty, [
                'clarifications' => ['I found more than one date in the question. Please ask about one date or one date range at a time.'],
                'input' => $distinct[0]['raw'],
            ]);
        }

        $match = $distinct[0];
        $raw = $match['raw'];

        if (isset($match['numeric'])) {
            [$a, $b, $y] = $match['numeric'];
            $numeric = $this->parseNumericParts($a, $b, $y, $raw);
            if (isset($numeric['error'])) {
                return array_merge($empty, ['clarifications' => [$numeric['error']], 'input' => $raw]);
            }
            if ($numeric['ambiguous']) {
                $options = $numeric['options'];
                $matched = $this->matchDateConfirmation($confirmations, $options);
                if ($matched !== null) {
                    return array_merge($empty, [
                        'dateFrom' => $matched['date_from'],
                        'dateTo' => $matched['date_to'],
                        'assumptions' => ["Date confirmed as {$matched['label']}."],
                        'input' => $raw,
                    ]);
                }
                $clarifications = [$this->dateAmbiguityMessage($raw, $options)];
                if ($this->hasDateConfirmation($confirmations)) {
                    $clarifications[] = 'The selected date is not one of the possible readings — choose one below.';
                }

                return array_merge($empty, [
                    'ambiguous' => true,
                    'options' => $options,
                    'clarifications' => $clarifications,
                    'input' => $raw,
                ]);
            }

            return array_merge($empty, [
                'dateFrom' => $numeric['date_from'],
                'dateTo' => $numeric['date_to'],
                'assumptions' => $numeric['assumption'] ? [$numeric['assumption']] : [],
                'input' => $raw,
            ]);
        }

        // Named / ISO date
        $iso = $match['iso'] ?? null;
        if ($iso === null) {
            return array_merge($empty, ['clarifications' => ["\"{$raw}\" is not a valid calendar date."], 'input' => $raw]);
        }

        $assumptions = [];
        if ($this->confirmationMatchesDate($confirmations, ['date_from' => $iso, 'date_to' => $iso])) {
            $assumptions[] = 'Date confirmed as '.Carbon::parse($iso)->format('j F Y').'.';
        }

        return array_merge($empty, [
            'dateFrom' => $iso,
            'dateTo' => $iso,
            'assumptions' => $assumptions,
            'input' => $raw,
        ]);
    }

    private function hasDateConfirmation(array $confirmations): bool
    {
        return trim((string) ($confirmations['date_from'] ?? '')) !== ''
            && trim((string) ($confirmations['date_to'] ?? '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $confirmations
     * @param  list<array{date_from: string, date_to: string, label: string, convention: string}>  $options
     * @return array{date_from: string, date_to: string, label: string, convention: string}|null
     */
    private function matchDateConfirmation(array $confirmations, array $options): ?array
    {
        if (! $this->hasDateConfirmation($confirmations)) {
            return null;
        }
        $from = trim((string) $confirmations['date_from']);
        $to = trim((string) $confirmations['date_to']);
        foreach ($options as $option) {
            if ($option['date_from'] === $from && $option['date_to'] === $to) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $confirmations
     */
    private function confirmationMatchesDate(array $confirmations, array $option): bool
    {
        if (! $this->hasDateConfirmation($confirmations)) {
            return false;
        }

        return trim((string) $confirmations['date_from']) === $option['date_from']
            && trim((string) $confirmations['date_to']) === $option['date_to'];
    }

    /**
     * @return array{date_from: string, date_to: string}|array{error: string}|null
     */
    private function rangeFromIso(?string $iso1, ?string $iso2, string $raw): ?array
    {
        if ($iso1 === null || $iso2 === null) {
            return ['error' => "The date range \"{$raw}\" contains an invalid calendar date."];
        }
        if ($iso1 > $iso2) {
            return ['error' => "The date range \"{$raw}\" is inverted — the start date is after the end date."];
        }

        return ['date_from' => $iso1, 'date_to' => $iso2, 'ambiguous' => false, 'assumption' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNumericRange(string $raw1, string $raw2, string $rangeRaw): array
    {
        $p1 = preg_split('/[\/.-]/', $raw1);
        $p2 = preg_split('/[\/.-]/', $raw2);
        if (! $p1 || ! $p2 || count($p1) !== 3 || count($p2) !== 3) {
            return ['error' => "The date range \"{$rangeRaw}\" could not be read. Use YYYY-MM-DD dates."];
        }
        [$a1, $b1, $y1] = array_map('intval', $p1);
        [$a2, $b2, $y2] = array_map('intval', $p2);

        $dmy1 = checkdate($b1, $a1, $y1) ? sprintf('%04d-%02d-%02d', $y1, $b1, $a1) : null;
        $mdy1 = checkdate($a1, $b1, $y1) ? sprintf('%04d-%02d-%02d', $y1, $a1, $b1) : null;
        $dmy2 = checkdate($b2, $a2, $y2) ? sprintf('%04d-%02d-%02d', $y2, $b2, $a2) : null;
        $mdy2 = checkdate($a2, $b2, $y2) ? sprintf('%04d-%02d-%02d', $y2, $a2, $b2) : null;

        if ($dmy1 === null && $mdy1 === null) {
            return ['error' => "\"{$raw1}\" is not a valid calendar date."];
        }
        if ($dmy2 === null && $mdy2 === null) {
            return ['error' => "\"{$raw2}\" is not a valid calendar date."];
        }

        $options = [];
        if ($dmy1 !== null && $dmy2 !== null && $dmy1 <= $dmy2) {
            $options[] = [
                'date_from' => $dmy1, 'date_to' => $dmy2,
                'label' => $this->formatDateLabel($dmy1).' to '.$this->formatDateLabel($dmy2).' (DD/MM)',
                'convention' => 'DD/MM',
            ];
        }
        if ($mdy1 !== null && $mdy2 !== null && $mdy1 <= $mdy2) {
            if ($options === [] || $mdy1 !== $dmy1 || $mdy2 !== $dmy2) {
                $options[] = [
                    'date_from' => $mdy1, 'date_to' => $mdy2,
                    'label' => $this->formatDateLabel($mdy1).' to '.$this->formatDateLabel($mdy2).' (MM/DD)',
                    'convention' => 'MM/DD',
                ];
            }
        }

        if ($options === []) {
            if (($dmy1 !== null && $dmy2 !== null && $dmy1 > $dmy2) || ($mdy1 !== null && $mdy2 !== null && $mdy1 > $mdy2)) {
                return ['error' => "The date range \"{$rangeRaw}\" is inverted — the start date is after the end date."];
            }

            return ['error' => "The date range \"{$rangeRaw}\" mixes date formats or is invalid. Use YYYY-MM-DD dates."];
        }

        if (count($options) === 1) {
            $only = $options[0];
            $ambig = ! ($dmy1 !== null && $dmy2 !== null) && ($mdy1 !== null && $mdy2 !== null);

            return [
                'date_from' => $only['date_from'],
                'date_to' => $only['date_to'],
                'ambiguous' => false,
                'assumption' => $ambig ? "Read the range as {$only['label']} — the only valid calendar interpretation." : null,
            ];
        }

        return ['ambiguous' => true, 'options' => $options];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNumericParts(int $a, int $b, int $year, string $raw): array
    {
        $dmyValid = checkdate($b, $a, $year);
        $mdyValid = checkdate($a, $b, $year);

        if (! $dmyValid && ! $mdyValid) {
            return ['error' => "\"{$raw}\" is not a valid calendar date."];
        }

        if ($dmyValid && $mdyValid) {
            $dmy = sprintf('%04d-%02d-%02d', $year, $b, $a);
            $mdy = sprintf('%04d-%02d-%02d', $year, $a, $b);
            if ($dmy === $mdy) {
                return ['date_from' => $dmy, 'date_to' => $dmy, 'ambiguous' => false, 'assumption' => null];
            }

            return [
                'ambiguous' => true,
                'options' => [
                    ['date_from' => $dmy, 'date_to' => $dmy, 'label' => $this->formatDateLabel($dmy).' (DD/MM)', 'convention' => 'DD/MM'],
                    ['date_from' => $mdy, 'date_to' => $mdy, 'label' => $this->formatDateLabel($mdy).' (MM/DD)', 'convention' => 'MM/DD'],
                ],
            ];
        }

        if ($dmyValid) {
            $iso = sprintf('%04d-%02d-%02d', $year, $b, $a);

            return ['date_from' => $iso, 'date_to' => $iso, 'ambiguous' => false, 'assumption' => null];
        }

        $iso = sprintf('%04d-%02d-%02d', $year, $a, $b);

        return [
            'date_from' => $iso, 'date_to' => $iso, 'ambiguous' => false,
            'assumption' => "Read \"{$raw}\" as ".Carbon::parse($iso)->format('j F Y').' (MM/DD/YYYY) — the only valid calendar interpretation.',
        ];
    }

    private function parseSingleNamedDate(string $value): ?string
    {
        $M = self::MonthPattern;
        if (preg_match("/^(\\d{1,2})(?:st|nd|rd|th)?\\s+({$M}),?\\s+(\\d{4})$/i", trim($value), $m)) {
            return $this->dayMonthYearIso((int) $m[1], $this->monthNumber($m[2]), (int) $m[3]);
        }
        if (preg_match("/^({$M})\\s+(\\d{1,2})(?:st|nd|rd|th)?,?\\s+(\\d{4})$/i", trim($value), $m)) {
            return $this->dayMonthYearIso((int) $m[2], $this->monthNumber($m[1]), (int) $m[3]);
        }

        return null;
    }

    private function parseIsoDateToken(string $token): ?string
    {
        if (! preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', trim($token), $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
    }

    private function dayMonthYearIso(int $day, ?int $month, int $year): ?string
    {
        if ($month === null || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function monthNumber(string $token): ?int
    {
        $key = strtolower(rtrim(trim($token), '.'));
        $key = AirportNameNormalizer::normalize($key);

        return self::Months[$key] ?? null;
    }

    private function formatDateLabel(string $iso): string
    {
        return Carbon::parse($iso)->format('j F Y');
    }

    /**
     * @param  array{date_from: string, date_to: string, label: string}  $option
     */
    private function formatOptionText(array $option): string
    {
        return $this->formatDateLabel($option['date_from']).' to '.$this->formatDateLabel($option['date_to'])." ({$option['convention']})";
    }

    /**
     * @param  list<array{date_from: string, date_to: string, label: string, convention: string}>  $options
     */
    private function dateAmbiguityMessage(string $raw, array $options): string
    {
        $labels = array_map(fn ($o) => $o['label'], $options);

        return "The date \"{$raw}\" is ambiguous: it could mean ".implode(' or ', $labels).'. Choose one before searching.';
    }

    /**
     * @param  list<array{date_from: string, date_to: string, label: string, convention: string}>  $options
     */
    private function dateRangeAmbiguityMessage(string $raw, array $options): string
    {
        $labels = array_map(fn ($o) => $o['label'], $options);

        return "The date range \"{$raw}\" is ambiguous: it could mean ".implode(' or ', $labels).'. Choose one before searching.';
    }

    /**
     * @return list<array{code: string, name: string, pos: int}>
     */
    private function matchCountries(string $text): array
    {
        $normQ = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($text)));
        $countries = Country::get(['code', 'name']);
        $found = [];

        foreach ($countries as $country) {
            $name = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize((string) $country->name)));
            if ($name === '') {
                continue;
            }
            if (preg_match('/\b'.preg_quote($name, '/').'\b/u', $normQ, $m, PREG_OFFSET_CAPTURE)) {
                $pos = $m[0][1];
                if (! isset($found[$country->code]) || $pos < $found[$country->code]['pos']) {
                    $found[$country->code] = ['code' => $country->code, 'name' => $country->name, 'pos' => $pos];
                }
            }
        }

        foreach (self::CountryAliases as $alias => $code) {
            if (isset($found[$code])) {
                continue;
            }
            $aliasNorm = mb_strtolower(AirportNameNormalizer::normalize($alias));
            if (preg_match('/\b'.preg_quote($aliasNorm, '/').'\b/u', $normQ, $m, PREG_OFFSET_CAPTURE)) {
                $name = $countries->firstWhere('code', $code)?->name;
                if ($name !== null) {
                    $found[$code] = ['code' => $code, 'name' => $name, 'pos' => $m[0][1]];
                }
            }
        }

        $list = array_values($found);
        usort($list, fn ($a, $b) => [$a['pos'], $a['code']] <=> [$b['pos'], $b['code']]);

        return $list;
    }

    /**
     * @param  array<string, mixed>  $confirmations
     * @return array{airports: list<array{iata: string, name: string, city: ?string, countryCode: ?string, countryName: ?string}>, ambiguous: bool, options: list<array<string, mixed>>, query: ?string, unknown_code: ?string}
     */
    private function matchAirports(string $text, array $confirmations): array
    {
        $all = Airport::with('country')->get(['id', 'iata_code', 'name', 'city', 'country_id'])
            ->map(fn ($a) => [
                'iata' => strtoupper(trim((string) $a->iata_code)),
                'name' => (string) $a->name,
                'city' => $a->city !== null && $a->city !== '' ? (string) $a->city : null,
                'countryCode' => $a->country?->code,
                'countryName' => $a->country?->name,
            ])->all();

        if ($all === []) {
            return ['airports' => [], 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => null];
        }

        $byCode = [];
        foreach ($all as $a) {
            $byCode[$a['iata']] = $a;
        }

        $confirmedAirport = strtoupper(trim((string) ($confirmations['airport'] ?? '')));

        // Tokens that are city names somewhere in the database (London,
        // Paris, Istanbul, ...) must not identify an airport as a name token
        // — "London airport" is ambiguous, not just London Luton/Southend.
        $globalCityTokens = [];
        foreach ($all as $a) {
            if ($a['city'] === null) {
                continue;
            }
            foreach ($this->cityTokens($a['city']) as $t) {
                $globalCityTokens[$t] = true;
            }
        }

        // --- Explicit IATA codes ---
        $codeMatches = [];
        $unknownTokens = [];

        $followedByAirport = function (int $offset) use ($text): bool {
            return (bool) preg_match('/^\s+airports?\b/i', substr($text, $offset + 3, 20));
        };

        preg_match_all('/(?<![A-Za-z0-9])([A-Z]{3})(?![A-Za-z0-9])/', $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[1] as [$token, $offset]) {
            $lower = strtolower($token);
            $followed = $followedByAirport($offset);
            if (in_array($lower, self::NonAirportAcronyms, true)) {
                continue;
            }
            if (in_array($lower, self::CalendarWords, true) && ! $followed) {
                continue;
            }
            if (in_array($lower, self::CommonWords, true) && ! $followed) {
                continue;
            }
            if (isset($byCode[$token])) {
                $codeMatches[$token] = min($codeMatches[$token] ?? PHP_INT_MAX, $offset);
            } else {
                $unknownTokens[$token] = $offset;
            }
        }

        // Lower/mixed-case code immediately followed by "airport" (e.g. "ams airport").
        preg_match_all('/(?<![A-Za-z0-9])([A-Za-z]{3})\s+airports?\b/i', $text, $m2, PREG_OFFSET_CAPTURE);
        foreach ($m2[1] as [$token, $offset]) {
            $upper = strtoupper($token);
            $lower = strtolower($token);
            if (in_array($lower, self::NonAirportAcronyms, true) || in_array($lower, self::CalendarWords, true) || in_array($lower, self::CommonWords, true)) {
                continue;
            }
            if (isset($byCode[$upper])) {
                $codeMatches[$upper] = min($codeMatches[$upper] ?? PHP_INT_MAX, $offset);
            }
        }

        if ($codeMatches !== []) {
            asort($codeMatches);
            $airports = [];
            foreach (array_keys($codeMatches) as $code) {
                $airports[] = $byCode[$code];
            }
            if ($confirmedAirport !== '' && isset($byCode[$confirmedAirport])) {
                // A code in the question is already explicit; confirmation is redundant.
                $airports = [$byCode[$confirmedAirport]];
            }

            return ['airports' => $airports, 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => null];
        }

        // Unknown uppercase code next to "airport" (or after at/in/for) that is not in the DB.
        $unknownCode = null;
        foreach ($unknownTokens as $token => $offset) {
            $lower = strtolower($token);
            if (in_array($lower, self::NonAirportAcronyms, true) || in_array($lower, self::CalendarWords, true) || in_array($lower, self::CommonWords, true)) {
                continue;
            }
            $nearAirport = $followedByAirport($offset)
                || (bool) preg_match('/\bairports?\s+(?:code\s+|at\s+|in\s+)?$/i', substr($text, 0, $offset))
                || (bool) preg_match('/(?:\bat|\bin|\bfor)\s+$/i', substr($text, 0, $offset));
            if ($nearAirport) {
                $unknownCode = $token;
                break;
            }
        }
        if ($unknownCode !== null && ! isset($byCode[$unknownCode])) {
            return ['airports' => [], 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => $unknownCode];
        }

        // --- Names and cities ---
        $normQ = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($text)));
        $qWords = array_flip(array_values(array_filter(preg_split('/[^a-z0-9]+/', $normQ) ?: [], fn ($w) => $w !== '')));

        $fullNameMatches = [];
        foreach ($all as $a) {
            $full = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($a['name'])));
            if ($full !== '' && preg_match('/\b'.preg_quote($full, '/').'\b/u', $normQ)) {
                $fullNameMatches[] = ['airport' => $a, 'length' => strlen($full)];
            }
        }
        if ($fullNameMatches !== []) {
            usort($fullNameMatches, fn ($a, $b) => $b['length'] <=> $a['length']);
            $candidates = array_map(fn ($f) => $f['airport'], $fullNameMatches);
            $candidates = $this->uniqueAirports($candidates);
            $query = $fullNameMatches[0]['airport']['name'];

            return $this->finalizeAirportCandidates($candidates, $query, $confirmedAirport);
        }

        // Distinctive name tokens (city tokens and generic words excluded).
        $distinctiveMatches = [];
        foreach ($all as $a) {
            $tokens = $this->distinctiveNameTokens($a['name'], $a['city'], $globalCityTokens);
            if ($tokens === []) {
                continue;
            }
            $matched = 0;
            $hits = [];
            foreach ($tokens as $t) {
                if (isset($qWords[$t])) {
                    $matched++;
                    $hits[] = $t;
                }
            }
            if ($matched === 0) {
                continue;
            }
            $distinctiveMatches[] = ['airport' => $a, 'matched' => $matched, 'total' => count($tokens), 'hit' => implode(' ', $hits)];
        }
        if ($distinctiveMatches !== []) {
            $full = array_values(array_filter($distinctiveMatches, fn ($m) => $m['matched'] === $m['total']));
            $pool = $full !== [] ? $full : null;
            if ($pool === null) {
                $max = max(array_column($distinctiveMatches, 'matched'));
                $pool = array_values(array_filter($distinctiveMatches, fn ($m) => $m['matched'] === $max));
            }
            usort($pool, fn ($a, $b) => $a['airport']['iata'] <=> $b['airport']['iata']);
            $candidates = $this->uniqueAirports(array_map(fn ($m) => $m['airport'], $pool));

            return $this->finalizeAirportCandidates($candidates, $pool[0]['hit'], $confirmedAirport);
        }

        // City tokens: exact city / comma-segment phrase first, then loose
        // token overlap (e.g. "Frankfurt" -> Frankfurt am Main).
        $cityMatches = [];
        foreach ($all as $a) {
            if ($a['city'] === null) {
                continue;
            }
            $exact = false;
            foreach ($this->cityPhrases($a['city']) as $phrase) {
                if (preg_match('/\b'.preg_quote($phrase, '/').'\b/u', $normQ)) {
                    $exact = true;
                    break;
                }
            }
            $tokens = $this->cityTokens($a['city']);
            $matched = 0;
            $hits = [];
            foreach ($tokens as $t) {
                if (isset($qWords[$t])) {
                    $matched++;
                    $hits[] = $t;
                }
            }
            if ($exact || $matched > 0) {
                $cityMatches[] = ['airport' => $a, 'exact' => $exact, 'matched' => $matched, 'hit' => implode(' ', $hits)];
            }
        }
        if ($cityMatches !== []) {
            $exactPool = array_values(array_filter($cityMatches, fn ($m) => $m['exact']));
            $pool = $exactPool !== [] ? $exactPool : null;
            if ($pool === null) {
                $max = max(array_column($cityMatches, 'matched'));
                $pool = array_values(array_filter($cityMatches, fn ($m) => $m['matched'] === $max));
            }
            usort($pool, fn ($a, $b) => $a['airport']['iata'] <=> $b['airport']['iata']);
            $candidates = $this->uniqueAirports(array_map(fn ($m) => $m['airport'], $pool));
            $query = $pool[0]['hit'] !== '' ? $pool[0]['hit'] : $this->cityPhrases($pool[0]['airport']['city'])[0];

            return $this->finalizeAirportCandidates($candidates, $query, $confirmedAirport);
        }

        return ['airports' => [], 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => null];
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function uniqueAirports(array $candidates): array
    {
        $seen = [];
        $out = [];
        foreach ($candidates as $c) {
            if (! isset($seen[$c['iata']])) {
                $seen[$c['iata']] = true;
                $out[] = $c;
            }
        }
        usort($out, fn ($a, $b) => $a['iata'] <=> $b['iata']);

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{airports: list<array<string, mixed>>, ambiguous: bool, options: list<array<string, mixed>>, query: ?string, unknown_code: ?string}
     */
    private function finalizeAirportCandidates(array $candidates, string $query, string $confirmedAirport): array
    {
        if (count($candidates) === 1) {
            return ['airports' => $candidates, 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => null];
        }

        if ($confirmedAirport !== '') {
            foreach ($candidates as $c) {
                if ($c['iata'] === $confirmedAirport) {
                    return ['airports' => [$c], 'ambiguous' => false, 'options' => [], 'query' => null, 'unknown_code' => null];
                }
            }
        }

        $options = array_map(fn ($c) => [
            'iata' => $c['iata'],
            'name' => $c['name'],
            'city' => $c['city'],
            'countryName' => $c['countryName'],
        ], $candidates);

        return ['airports' => [], 'ambiguous' => true, 'options' => $options, 'query' => $query, 'unknown_code' => null];
    }

    /**
     * @param  array<string, bool>  $globalCityTokens
     * @return list<string>
     */
    private function distinctiveNameTokens(string $name, ?string $city, array $globalCityTokens = []): array
    {
        $normalized = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($name)));
        $cityTokens = $city !== null ? $this->allCityTokens($city) : [];

        $tokens = [];
        foreach (preg_split('/[^a-z0-9]+/', $normalized) ?: [] as $t) {
            if (strlen($t) < 4 || ctype_digit($t) || in_array($t, self::GenericTokens, true) || in_array($t, $cityTokens, true)) {
                continue;
            }
            if (isset($globalCityTokens[$t])) {
                continue;
            }
            $tokens[$t] = true;
        }

        return array_keys($tokens);
    }

    /**
     * @return list<string>
     */
    private function cityTokens(string $city): array
    {
        $tokens = [];
        foreach ($this->allCityTokens($city) as $t) {
            if (strlen($t) >= 4 && ! ctype_digit($t) && ! in_array($t, self::GenericTokens, true)) {
                $tokens[$t] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * City name phrases usable for exact matching: parenthetical details
     * removed, then the full remainder and each comma-separated segment.
     *
     * @return list<string>
     */
    private function cityPhrases(string $city): array
    {
        $clean = preg_replace('/\([^)]*\)/u', ' ', $city) ?? $city;
        $clean = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($clean)));
        $phrases = [];
        $full = trim($clean, ' ,.-');
        if ($full !== '') {
            $phrases[$full] = true;
        }
        foreach (explode(',', $clean) as $segment) {
            $segment = trim($segment, ' ,.-');
            if ($segment !== '' && strlen($segment) >= 4 && ! in_array($segment, self::GenericTokens, true)) {
                $phrases[$segment] = true;
            }
        }

        return array_keys($phrases);
    }

    /**
     * @return list<string>
     */
    private function allCityTokens(string $city): array
    {
        $normalized = mb_strtolower($this->collapseSpaces(AirportNameNormalizer::normalize($city)));
        $tokens = [];
        foreach (preg_split('/[^a-z0-9]+/', $normalized) ?: [] as $t) {
            if ($t !== '') {
                $tokens[$t] = true;
            }
        }

        return array_keys($tokens);
    }
}
