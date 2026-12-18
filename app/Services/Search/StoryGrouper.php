<?php

namespace App\Services\Search;

use Carbon\Carbon;

/**
 * Deterministic story grouping for kept Live Search results.
 *
 * Exact-URL dedupe happens before this step. This grouper only identifies
 * obvious syndicated/duplicate copies that survived with a different URL
 * (Reuters + MSN/Yahoo reprints, repeated Google News redirects, tracking
 * variants). It never deletes or hides a source row: every row is returned
 * in the flat source list, with group/source ids and a primary flag, and the
 * group structure keeps all alternates.
 *
 * Matching is intentionally conservative: a missed duplicate is better than
 * merging two different events. Fuzzy matches require compatible dates,
 * overlapping event categories and very high title/snippet similarity.
 * Because engines format snippets differently (Google News RSS descriptions
 * include the headline + source, whereas Brave returns a publisher
 * description), the same resolved publisher and compatible dates with a
 * near-identical headline also group across different engines. Official
 * sources are only ever fuzzy-merged with another Official row from the
 * same publisher domain; an official statement and a news report about
 * it stay separate groups (including across engines). Platform rows keep
 * their own Unverified tier and resolved flag and can never become primary
 * over a resolved publisher.
 */
class StoryGrouper
{
    private const TitleThreshold = 0.9;

    private const SnippetThreshold = 0.85;

    private const MaxDateDistanceDays = 2;

    /**
     * Query parameters that never identify an article.
     *
     * @var list<string>
     */
    private const TrackingParams = [
        'gclid', 'fbclid', 'msclkid', 'mc_cid', 'mc_eid', 'igshid',
        'ocid', 'oc', 'cmp', 'ref_src', 'ref_url', 'guccounter', 'smid',
        'yclid', '_ga', '_gl',
    ];

    /**
     * Common English words that add noise to token similarity without
     * distinguishing one story from another.
     *
     * @var list<string>
     */
    private const StopWords = [
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'at', 'for',
        'from', 'by', 'with', 'as', 'is', 'are', 'was', 'were', 'be', 'been',
        'has', 'have', 'had', 'it', 'its', 'this', 'that', 'after', 'before',
        'over', 'under', 'amid', 'into', 'about', 'says', 'said', 'new',
        'latest', 'update', 'updates', 'live', 'news',
    ];

    /**
     * Group filtered result rows and assign deterministic ids.
     *
     * Groups are created in input order (the filterer's ranking); members are
     * re-ordered with the deterministic primary comparator, primary first.
     * Source ids are assigned sequentially across the flattened grouped order
     * so a non-duplicate result list keeps exactly the same order and ids it
     * had before grouping.
     *
     * @param  list<array<string, mixed>>  $results
     * @return array{
     *     sources: list<array<string, mixed>>,
     *     groups: list<array{
     *         group_id: string,
     *         primary_source_id: string,
     *         source_ids: list<string>,
     *         source_count: int,
     *         primary: array<string, mixed>,
     *         alternates: list<array<string, mixed>>
     *     }>
     * }
     */
    public function group(array $results): array
    {
        $features = [];
        foreach ($results as $index => $row) {
            if (is_array($row)) {
                $features[$index] = $this->features($row);
            }
        }

        // Single-link against the group's first (highest-ranked) member.
        // Comparing against every member would let near-duplicates chain two
        // unrelated events together; comparing against the anchor keeps each
        // group centred on one story.
        $clusters = [];
        foreach (array_keys($features) as $index) {
            $placed = false;
            foreach ($clusters as &$cluster) {
                $anchor = $cluster[0];
                if ($this->isDuplicate($features[$anchor], $features[$index])) {
                    $cluster[] = $index;
                    $placed = true;
                    break;
                }
            }
            unset($cluster);

            if (! $placed) {
                $clusters[] = [$index];
            }
        }

        $sources = [];
        $groups = [];
        $sourceCounter = 0;

        foreach ($clusters as $groupIndex => $indices) {
            usort($indices, function (int $left, int $right) use ($features): int {
                $comparison = $this->comparePrimary($features[$left], $features[$right]);

                return $comparison !== 0 ? $comparison : $left <=> $right;
            });

            $groupId = 'G'.($groupIndex + 1);
            $sourceIds = [];
            $primary = null;
            $alternates = [];

            foreach ($indices as $position => $index) {
                $sourceCounter++;
                $sourceId = 'S'.$sourceCounter;

                $row = $results[$index];
                $row['group_id'] = $groupId;
                $row['source_id'] = $sourceId;
                $row['is_group_primary'] = $position === 0;

                $sourceIds[] = $sourceId;
                $sources[] = $row;

                if ($position === 0) {
                    $primary = $row;
                } else {
                    $alternates[] = $row;
                }
            }

            $groups[] = [
                'group_id' => $groupId,
                'primary_source_id' => $sourceIds[0],
                'source_ids' => $sourceIds,
                'source_count' => count($sourceIds),
                'primary' => $primary,
                'alternates' => $alternates,
            ];
        }

        return ['sources' => $sources, 'groups' => $groups];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function features(array $row): array
    {
        $url = trim((string) ($row['url'] ?? ''));
        $title = $this->stripPublisherSuffix(
            trim((string) ($row['title'] ?? '')),
            trim((string) ($row['source'] ?? ''))
        );
        $snippet = trim((string) ($row['snippet'] ?? ''));

        $titleTokens = $this->tokens($title);
        $snippetTokens = $this->tokens($snippet);

        $publisherDomain = strtolower(trim((string) ($row['publisherDomain'] ?? '')));
        $publisherDomain = preg_replace('/^www\./', '', $publisherDomain) ?? $publisherDomain;
        if ($publisherDomain === '') {
            $publisherDomain = strtolower(trim((string) ($row['domain'] ?? '')));
            $publisherDomain = preg_replace('/^www\./', '', $publisherDomain) ?? $publisherDomain;
        }
        if ($publisherDomain === '') {
            $publisherDomain = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
            $publisherDomain = preg_replace('/^www\./', '', $publisherDomain) ?? $publisherDomain;
        }

        $tier = (int) ($row['tier'] ?? 4);

        return [
            'url_key' => $this->normalizedUrl($url),
            'title_tokens' => $titleTokens,
            'snippet_tokens' => $snippetTokens,
            'title_norm' => implode(' ', $titleTokens),
            'snippet_norm' => implode(' ', $snippetTokens),
            'date' => $this->normalizeDate($row['date'] ?? null),
            'categories' => ResultFilterer::eventCategories($title.' '.$snippet),
            'official' => $tier === 1 || (string) ($row['tierLabel'] ?? '') === 'Official',
            'tier' => $tier,
            'resolved' => (bool) ($row['publisherResolved'] ?? false),
            'publisher_key' => $publisherDomain,
            'engine' => trim((string) ($row['engine'] ?? '')),
            'redirect_host' => $this->isAggregatorRedirect($url),
            'url_sort' => $url,
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function isDuplicate(array $a, array $b): bool
    {
        // Exact normalized URL always means the same article. This is the
        // only match allowed across an Official/non-Official boundary.
        if ($a['url_key'] !== '' && $a['url_key'] === $b['url_key']) {
            return true;
        }

        // Official protection: never fuzzy-merge an official statement with a
        // news report or a different official publisher. Same-domain official
        // copies may still be grouped when the text is near-identical.
        if ($a['official'] || $b['official']) {
            if (! ($a['official'] && $b['official'])) {
                return false;
            }
            if ($a['publisher_key'] === '' || $a['publisher_key'] !== $b['publisher_key']) {
                return false;
            }
        }

        $exactText = $a['title_norm'] !== ''
            && $a['title_norm'] === $b['title_norm']
            && $a['snippet_norm'] !== ''
            && $a['snippet_norm'] === $b['snippet_norm'];

        // Both dates present: the story must be from the same publication
        // window. Missing dates are only tolerated for an exact normalized
        // title + snippet match (same wording, same headline).
        if ($a['date'] !== null && $b['date'] !== null) {
            if (! $this->datesCompatible($a['date'], $b['date'])) {
                return false;
            }
        } elseif (! $exactText) {
            return false;
        }

        if (array_intersect($a['categories'], $b['categories']) === []) {
            return false;
        }

        if ($exactText) {
            return true;
        }

        $titleSimilarity = $this->dice($a['title_tokens'], $b['title_tokens']);
        $snippetSimilarity = $this->dice($a['snippet_tokens'], $b['snippet_tokens']);

        if ($titleSimilarity >= self::TitleThreshold && $snippetSimilarity >= self::SnippetThreshold) {
            return true;
        }

        // Cross-engine copies of the same story: engines present snippets
        // differently (Google News RSS descriptions repeat the headline plus
        // source, Brave returns the publisher description), so a low snippet
        // overlap must not leave two groups for one article. Require a
        // non-empty resolved publisher match, different engines and a
        // near-identical headline; dates are already required to be present
        // and compatible above (missing dates only pass exactText).
        // Official rows never take this looser path.
        if ($a['official'] || $b['official']) {
            return false;
        }

        $samePublisher = $a['publisher_key'] !== '' && $a['publisher_key'] === $b['publisher_key'];
        $crossEngine = $a['engine'] !== '' && $b['engine'] !== '' && $a['engine'] !== $b['engine'];

        return $samePublisher && $crossEngine && $titleSimilarity >= self::TitleThreshold;
    }

    private function isAggregatorRedirect(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        return $host === 'news.google.com' || str_ends_with($host, '.news.google.com');
    }

    private function datesCompatible(string $a, string $b): bool
    {
        return abs(Carbon::parse($a)->diffInDays(Carbon::parse($b))) <= self::MaxDateDistanceDays;
    }

    /**
     * Primary selection order: best tier, then resolved publisher, then the
     * earliest publication date (original before reprint), then a direct
     * publisher link over a Google News redirect, then publisher domain and
     * URL. The final URL key makes the order total and stable.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function comparePrimary(array $a, array $b): int
    {
        if ($a['tier'] !== $b['tier']) {
            return $a['tier'] <=> $b['tier'];
        }

        if ($a['resolved'] !== $b['resolved']) {
            return $a['resolved'] ? -1 : 1;
        }

        if ($a['date'] !== $b['date']) {
            if ($a['date'] === null) {
                return 1;
            }
            if ($b['date'] === null) {
                return -1;
            }

            return $a['date'] <=> $b['date'];
        }

        if ($a['redirect_host'] !== $b['redirect_host']) {
            return $a['redirect_host'] ? 1 : -1;
        }

        if ($a['publisher_key'] !== $b['publisher_key']) {
            return $a['publisher_key'] <=> $b['publisher_key'];
        }

        return $a['url_sort'] <=> $b['url_sort'];
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function dice(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($a, $b));

        return (2.0 * $intersection) / (count($a) + count($b));
    }

    /**
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        $tokens = [];
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $token) {
            if ($token === '' || mb_strlen($token) < 2 || in_array($token, self::StopWords, true)) {
                continue;
            }
            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }

    /**
     * Google News often appends " - Publisher" to the headline. Remove it
     * only when it matches the result's own source name, so a real headline
     * suffix is not discarded.
     */
    private function stripPublisherSuffix(string $title, string $sourceName): string
    {
        if ($title === '' || $sourceName === '') {
            return $title;
        }

        $quoted = preg_quote($sourceName, '/');
        $stripped = preg_replace('/\s+[-\x{2013}\x{2014}|]\s+'.$quoted.'\s*$/iu', '', $title);

        return trim($stripped ?? $title);
    }

    private function normalizedUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return rtrim(strtolower($url), '/');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if ($scheme === 'http') {
            $scheme = 'https';
        }

        $host = strtolower((string) $parts['host']);
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        $path = (string) ($parts['path'] ?? '');
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        $query = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $pairs = [];
            foreach (explode('&', (string) $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $key = strtolower(explode('=', $pair, 2)[0]);
                if ($key === '' || in_array($key, self::TrackingParams, true) || str_starts_with($key, 'utm_')) {
                    continue;
                }
                $pairs[] = $pair;
            }
            sort($pairs, SORT_STRING);
            $query = implode('&', $pairs);
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        if ($port === ':80' || $port === ':443') {
            $port = '';
        }

        return $scheme.'://'.$host.$port.$path.($query !== '' ? '?'.$query : '');
    }

    private function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
