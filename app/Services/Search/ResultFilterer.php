<?php

namespace App\Services\Search;

use Carbon\Carbon;

/**
 * Verifies and ranks live-search candidates: trusted source tier, English,
 * at least one event category, airport/country (or metro-cluster) relevance,
 * and for dated searches a publication window around the searched date.
 */
class ResultFilterer
{
    public function __construct(
        protected SourceTierEvaluator $tierEvaluator
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @return array<int, array<string, mixed>>
     */
    public function dedupe(array $results): array
    {
        $seen = [];
        $unique = [];
        foreach ($results as $result) {
            $key = rtrim(trim($result['url'] ?? ''), '/');
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $result;
        }

        return $unique;
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @return array<int, array<string, mixed>>
     */
    public function filter(array $results, FilterCriteria $criteria): array
    {
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of', 'main'];
        $normalizedCity = $criteria->city ? AirportNameNormalizer::normalize($criteria->city) : null;
        $normalizedName = AirportNameNormalizer::normalize($criteria->airportName);
        $cityTokens = $normalizedCity ? array_map('strtolower', preg_split('/[^A-Za-z]+/', $normalizedCity) ?: []) : [];
        $distinctive = array_values(array_filter(
            array_map('strtolower', preg_split('/[^A-Za-z]+/', $normalizedName) ?: []),
            fn ($t) => strlen($t) >= 4 && ! in_array($t, $generic, true) && ! in_array($t, $cityTokens, true)
        ));

        $tierBonus = [1 => 40, 2 => 25, 3 => 15, 4 => 5];
        $kept = [];
        $date = $criteria->date;

        // Undated ("live") searches must stay current: dated results older
        // than 180 days are dropped. Undated results are kept (they sort
        // below dated ones). Dated searches use the window below instead.
        $recencyCutoff = $date ? null : now()->subDays(180)->toDateString();

        foreach ($results as $result) {
            if ($recencyCutoff && ! empty($result['date']) && $result['date'] < $recencyCutoff) {
                continue;
            }

            $tier = $this->tierEvaluator->evaluate($result['domain'] ?? '', $distinctive);
            if ($tier === null) {
                // Unknown publisher: keep only when location, date and
                // circumstances all match, flagged as an unverified lead.
                $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
                $hasLocation = $this->hasLocation($text, $criteria);
                $hasDate = true;
                if ($date && ! empty($result['date'])) {
                    $days = (int) Carbon::parse($result['date'])->diffInDays(Carbon::parse($date), false);
                    $hasDate = $days >= -7 && $days <= 30;
                }
                $hasCircumstances = $this->eventCategories($text) !== [];
                if (! ($hasLocation && $hasDate && $hasCircumstances)) {
                    continue;
                }
                $tier = [4, 'Unverified'];
            }

            $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
            if ($this->isNonEnglishScript($text)) {
                continue;
            }

            $categories = $this->eventCategories($text);
            if ($categories === []) {
                continue;
            }

            $daysFromSearch = null;
            if ($date && ! empty($result['date'])) {
                $daysFromSearch = (int) Carbon::parse($result['date'])->diffInDays(Carbon::parse($date), false);
                // News may precede the event (warnings) by days or follow
                // it (reporting/follow-ups) for weeks.
                if ($daysFromSearch < -7 || $daysFromSearch > 30) {
                    continue;
                }
            }

            if ($criteria->countryMode) {
                // Country-wide search: the result must actually be about
                // this country — a named airport in it, or the country
                // itself in an aviation context. Generic coverage of
                // other countries does not count here.
                $mentionScore = $this->countryMentionScore($text, $criteria->countryName, $criteria->countryAirportCodes);
                if ($mentionScore === 0) {
                    continue;
                }
            } else {
                // Airport searches require an explicit location signal:
                // the airport code/name, its city, a metro sibling, a
                // regional alias, or the country with scope wording.
                // Generic aviation-event coverage alone (a story about a
                // different airport) is not enough.
                $mention = $this->airportMention($text, $criteria->code, $distinctive, $cityTokens, $criteria->countryName, $criteria->metroAirportCodes, $criteria->regionAliases);
                $mentionScore = $mention['score'];
                if ($mentionScore === 0) {
                    continue;
                }
            }

            $score = $mentionScore
                + min(30, 10 * count($categories))
                + ($tierBonus[$tier[0]] ?? 0)
                + ($date && $daysFromSearch !== null && abs($daysFromSearch) <= 2 ? 15 : 0);

            if ($score < 40) {
                continue;
            }

            $result['tier'] = $tier[0];
            $result['tierLabel'] = $tier[1];
            $result['score'] = $score;
            $kept[] = $result;
        }

        usort($kept, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($a['tier'] !== $b['tier']) {
                return $a['tier'] <=> $b['tier'];
            }
            if ($a['date'] && $b['date']) {
                return strcmp($b['date'], $a['date']);
            }

            return $a['date'] ? -1 : 1;
        });

        return $kept;
    }

    private function hasLocation(string $text, FilterCriteria $criteria): bool
    {
        if ($criteria->code === '') {
            return true;
        }

        if (stripos($text, $criteria->code) !== false || stripos($text, $criteria->airportName) !== false) {
            return true;
        }

        $normalizedName = AirportNameNormalizer::normalize($criteria->airportName);
        if ($normalizedName !== $criteria->airportName && stripos($text, $normalizedName) !== false) {
            return true;
        }

        foreach ($criteria->metroAirportCodes as $metroCode) {
            if ($metroCode !== '' && preg_match('/\b'.preg_quote($metroCode, '/').'\b/', $text)) {
                return true;
            }
        }

        foreach ($criteria->regionAliases as $alias) {
            if ($alias !== '' && preg_match('/\b'.preg_quote($alias, '/').'\b/i', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Relevance for country-wide searches: a named airport of the country
     * scores highest; the country name in an aviation context next.
     *
     * @param  list<string>  $countryAirportCodes
     */
    private function countryMentionScore(string $text, ?string $countryName, array $countryAirportCodes): int
    {
        foreach ($countryAirportCodes as $airportCode) {
            if ($airportCode !== '' && preg_match('/\b'.preg_quote($airportCode, '/').'\b/', $text)) {
                return 50;
            }
        }

        if ($countryName && stripos($text, $countryName) !== false
            && preg_match('/\b(airport\w*|airspace|air traffic|atc|flight\w*|airline\w*|strike\w*|closure\w*|disrupt\w*|cancel\w*|ground stop|nationwide)\b/i', $text)) {
            return 40;
        }

        return 0;
    }

    /**
     * @param  list<string>  $distinctive
     * @param  list<string>  $cityTokens
     * @param  list<string>  $metroAirportCodes
     * @param  list<string>  $regionAliases
     * @return array{any: bool, score: int}
     */
    private function airportMention(string $text, string $code, array $distinctive, array $cityTokens, ?string $countryName, array $metroAirportCodes = [], array $regionAliases = []): array
    {
        $score = 0;

        if ($code !== '' && preg_match('/\b'.preg_quote($code, '/').'\b/', $text)) {
            $score = max($score, 50);
        }
        foreach ($distinctive as $token) {
            if (stripos($text, $token) !== false) {
                $score = max($score, 40);
                break;
            }
        }

        $cityMentioned = false;
        foreach ($cityTokens as $token) {
            if (strlen($token) >= 4 && stripos($text, $token) !== false) {
                $cityMentioned = true;
                break;
            }
        }
        if ($cityMentioned && preg_match('/\b(airport\w*|airspace|flight\w*|airline\w*|air traffic|atc)\b/i', $text)) {
            $score = max($score, 25);
        }

        // Country name alone is not enough in airport mode: the source
        // must use scope wording that points beyond a single airport.
        if ($countryName && stripos($text, $countryName) !== false
            && preg_match('/\b(nationwide|country-wide|countrywide|across the country|all airports|multiple airports|several airports|airspace)\b/i', $text)) {
            $score = max($score, 25);
        }

        foreach ($regionAliases as $alias) {
            if ($alias !== '' && preg_match('/\b'.preg_quote($alias, '/').'\b/i', $text)
                && preg_match('/\b(airport\w*|airspace|flight\w*|airline\w*|air traffic|atc|strike\w*|closure\w*|disrupt\w*|cancel\w*|ground stop\w*)\b/i', $text)) {
                $score = max($score, 25);
                break;
            }
        }

        foreach ($metroAirportCodes as $metroCode) {
            if ($metroCode !== '' && $metroCode !== $code && preg_match('/\b'.preg_quote($metroCode, '/').'\b/', $text)
                && preg_match('/\b(airport\w*|airspace|flight\w*|airline\w*|air traffic|atc|strike\w*|closure\w*|disrupt\w*|cancel\w*|ground stop\w*)\b/i', $text)) {
                $score = max($score, 25);
                break;
            }
        }

        return ['any' => $score > 0, 'score' => $score];
    }

    /**
     * @return list<string>
     */
    private function eventCategories(string $text): array
    {
        $patterns = [
            'strike' => '/\b(strike\w*|walkout\w*|industrial action)\b/i',
            'closure' => '/\b(closure\w*|closed|ground stop\w*|halted|paused)\b/i',
            'disruption' => '/\b(disrupt\w*|cancel\w*|delay\w*)\b/i',
            'weather' => '/\b(storm\w*|weather|snow|fog|flood\w*|hurricane|thunderstorm)\b/i',
            'atc' => '/\b(air traffic|atc)\b/i',
            'security' => '/\b(drone|security|evacuat\w*)\b/i',
            'political' => '/\b(political instability|unrest|protest\w*|demonstration\w*)\b/i',
            'technical' => '/\b(technical|bird strike|medical\w*)\b/i',
        ];

        $found = [];
        foreach ($patterns as $name => $regex) {
            if (preg_match($regex, $text)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    private function isNonEnglishScript(string $text): bool
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if (! $letters) {
            return false;
        }
        $nonLatin = preg_match_all('/[\x{0400}-\x{04FF}\x{0590}-\x{05FF}\x{0600}-\x{06FF}\x{0370}-\x{03FF}\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}]/u', $text);

        return ($nonLatin / $letters) > 0.2;
    }
}
