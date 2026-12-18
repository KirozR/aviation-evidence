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
        [$kept, $reasons] = $this->filterWithReasons($results, $criteria);

        return $kept;
    }

    /**
     * Filter results and track reasons for filtering.
     *
     * @param  array<int, array<string, mixed>>  $results
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, int>} [kept results, reason counts]
     */
    public function filterWithReasons(array $results, FilterCriteria $criteria): array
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
        $reasons = [];

        // Publication window: dateFrom - 7 days through dateTo + 30 days
        // (single-date searches use dateFrom = dateTo = date). Undated
        // ("live") searches stay current: dated results older than 180 days
        // are dropped; undated results are kept and sort below dated ones.
        $bounds = $this->publicationWindow($criteria);
        $recencyCutoff = $criteria->date ? null : now()->subDays(180)->toDateString();

        foreach ($results as $result) {
            // Track reason for filtering
            $filterReason = null;

            if ($recencyCutoff && ! empty($result['date']) && $result['date'] < $recencyCutoff) {
                $filterReason = 'too_old';
            }

            $rawDate = $result['date'] ?? null;
            $pubDate = $rawDate !== null && trim((string) $rawDate) !== '' ? (string) $rawDate : null;
            $hasPubDate = $pubDate !== null;

            $publisher = $this->resolvePublisher($result);
            $tier = $publisher['resolved']
                ? $this->tierEvaluator->evaluate($publisher['domain'], $distinctive)
                : null;
            if ($tier === null) {
                // Unknown or platform-only publisher: keep only when
                // location, date and circumstances match, flagged as
                // an unverified lead. A missing date is never treated as a
                // publication-window match; the row stays visible only as an
                // undated lead and the report separates it from dated evidence.
                $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
                $hasLocation = $this->hasLocation($text, $criteria);
                $hasDate = ! $hasPubDate || $this->withinPublicationWindow($pubDate, $bounds);
                $hasCircumstances = self::eventCategories($text) !== [];
                if (! ($hasLocation && $hasDate && $hasCircumstances)) {
                    if ($filterReason === null) {
                        // Determine primary reason
                        if (! $hasLocation) {
                            $filterReason = 'no_location_match';
                        } elseif (! $hasDate) {
                            $filterReason = 'date_out_of_range';
                        } else {
                            $filterReason = 'no_event_category';
                        }
                    }
                } else {
                    $tier = [4, 'Unverified'];
                }
            }

            if ($filterReason) {
                $reasons[$filterReason] = ($reasons[$filterReason] ?? 0) + 1;

                continue;
            }

            $text = trim(($result['title'] ?? '').' '.($result['snippet'] ?? ''));
            if ($this->isNonEnglishScript($text)) {
                $reasons['non_english'] = ($reasons['non_english'] ?? 0) + 1;

                continue;
            }

            $categories = self::eventCategories($text);
            if ($categories === []) {
                $reasons['no_event_category'] = ($reasons['no_event_category'] ?? 0) + 1;

                continue;
            }
            if ($criteria->eventTypes !== [] && array_intersect($categories, $criteria->eventTypes) === []) {
                $reasons['event_type_mismatch'] = ($reasons['event_type_mismatch'] ?? 0) + 1;

                continue;
            }

            if ($bounds !== null && $hasPubDate && ! $this->withinPublicationWindow($pubDate, $bounds)) {
                $reasons['date_out_of_range'] = ($reasons['date_out_of_range'] ?? 0) + 1;

                continue;
            }
            $daysFromRange = $this->daysFromPublicationWindow($pubDate, $criteria);

            if ($criteria->countryMode) {
                // Country-wide search: the result must actually be about
                // this country — a named airport in it, or the country
                // itself in an aviation context. Generic coverage of
                // other countries does not count here.
                $mentionScore = $this->countryMentionScore($text, $criteria->countryName, $criteria->countryAirportCodes);
                if ($mentionScore === 0) {
                    $reasons['wrong_location'] = ($reasons['wrong_location'] ?? 0) + 1;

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
                    $reasons['wrong_location'] = ($reasons['wrong_location'] ?? 0) + 1;

                    continue;
                }
            }

            $score = $mentionScore
                + min(30, 10 * count($categories))
                + ($tierBonus[$tier[0]] ?? 0)
                + ($daysFromRange !== null && abs($daysFromRange) <= 2 ? 15 : 0);

            if ($score < 40) {
                $reasons['low_relevance'] = ($reasons['low_relevance'] ?? 0) + 1;

                continue;
            }
            if (! $hasPubDate) {
                // A missing date is a gap, not proof of recency: rank it below
                // dated results at otherwise equal relevance without dropping
                // previously kept evidence.
                $score -= 10;
            }

            $result['tier'] = $tier[0];
            $result['tierLabel'] = $tier[1];
            $result['score'] = $score;
            $result['dateMissing'] = ! $hasPubDate;
            $result['publisherDomain'] = $publisher['domain'];
            $result['publisherResolved'] = $publisher['resolved'];
            $result['publisherName'] = $tier[0] === 4 && ! $publisher['resolved']
                ? 'Publisher not identified'
                : $publisher['name'];
            $result['linkUrl'] = $result['url'] ?? '';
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

        return [$kept, $reasons];
    }

    /**
     * Publication window: dateFrom - 7 days through dateTo + 30 days.
     * A single-date search has dateFrom = dateTo = date.
     *
     * A missing publication date is never inside a dated window.
     *
     * @return array{from: Carbon, to: Carbon}|null
     */
    private function publicationWindow(FilterCriteria $criteria): ?array
    {
        if ($criteria->date === null || $criteria->date === '') {
            return null;
        }

        $from = Carbon::parse($criteria->date)->startOfDay();
        $to = Carbon::parse($criteria->dateTo ?: $criteria->date)->startOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        return [
            'from' => $from->copy()->subDays(7),
            'to' => $to->copy()->addDays(30),
        ];
    }

    /**
     * @param  array{from: Carbon, to: Carbon}|null  $bounds
     */
    private function withinPublicationWindow(?string $pubDate, ?array $bounds): bool
    {
        if ($bounds === null) {
            return true;
        }
        if ($pubDate === null || trim($pubDate) === '') {
            return false;
        }

        $d = Carbon::parse($pubDate)->startOfDay();

        return $d->greaterThanOrEqualTo($bounds['from']) && $d->lessThanOrEqualTo($bounds['to']);
    }

    /**
     * Days between a publication date and the searched range (0 when inside
     * it). Used only for ranking bonus near the event date.
     */
    private function daysFromPublicationWindow(?string $pubDate, FilterCriteria $criteria): ?int
    {
        if ($criteria->date === null || $criteria->date === '' || $pubDate === null || $pubDate === '') {
            return null;
        }

        $d = Carbon::parse($pubDate)->startOfDay();
        $from = Carbon::parse($criteria->date)->startOfDay();
        $to = Carbon::parse($criteria->dateTo ?: $criteria->date)->startOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        if ($d->lt($from)) {
            return (int) $d->diffInDays($from);
        }
        if ($d->gt($to)) {
            return -(int) $to->diffInDays($d);
        }

        return 0;
    }

    /**
     * Resolve the real publisher of a candidate. The clickable link may be
     * a platform/aggregator/redirect host (news.google.com etc.); trust must
     * come from the publisher domain when known. Platform hosts never count
     * as a publisher, so results without real publisher metadata are
     * unresolved ("Publisher not identified").
     *
     * @param  array<string, mixed>  $result
     * @return array{domain: ?string, name: string, resolved: bool}
     */
    private function resolvePublisher(array $result): array
    {
        $urlHost = strtolower((string) (parse_url((string) ($result['url'] ?? ''), PHP_URL_HOST) ?: ''));
        $urlHost = preg_replace('/^www\./', '', $urlHost) ?? $urlHost;

        $rawDomain = strtolower(trim((string) ($result['domain'] ?? '')));
        $rawDomain = preg_replace('/^www\./', '', $rawDomain) ?? $rawDomain;
        $rawDomain = rtrim($rawDomain, '.');

        $effective = null;
        if ($rawDomain !== '' && ! PlatformDomainGuard::blocks($rawDomain)) {
            $effective = $rawDomain;
        } elseif ($urlHost !== '' && ! PlatformDomainGuard::blocks($urlHost)) {
            $effective = $urlHost;
        }

        if ($effective === null) {
            return ['domain' => null, 'name' => 'Publisher not identified', 'resolved' => false];
        }

        $source = trim((string) ($result['source'] ?? ''));
        $hostLike = $source === ''
            || strtolower($source) === $rawDomain
            || strtolower($source) === $urlHost
            || strtolower($source) === 'www.'.$rawDomain
            || PlatformDomainGuard::blocks($source);

        return [
            'domain' => $effective,
            'name' => $hostLike ? $effective : $source,
            'resolved' => true,
        ];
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
     * Event categories shared with StoryGrouper so grouping uses the same
     * event vocabulary as filtering.
     *
     * @return list<string>
     */
    public static function eventCategories(string $text): array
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
