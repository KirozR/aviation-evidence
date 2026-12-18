<?php

namespace Tests\Unit\Search;

use App\Services\Search\StoryGrouper;
use Tests\TestCase;

class StoryGrouperTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => 'https://www.reuters.com/world/ams-strike',
            'linkUrl' => 'https://news.google.com/rss/articles/reuters-ams-strike',
            'source' => 'Reuters',
            'domain' => 'reuters.com',
            'publisherDomain' => 'reuters.com',
            'publisherResolved' => true,
            'publisherName' => 'Reuters',
            'tier' => 2,
            'tierLabel' => 'Reputable',
            'snippet' => 'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a strike on 5 June 2026.',
            'date' => '2026-06-05',
            'engine' => 'Google News',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function msnCopy(array $overrides = []): array
    {
        return $this->row(array_merge([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights - MSN',
            'url' => 'https://news.google.com/rss/articles/msn-ams-strike',
            'linkUrl' => 'https://news.google.com/rss/articles/msn-ams-strike',
            'source' => 'MSN',
            'domain' => 'www.msn.com',
            'publisherDomain' => null,
            'publisherResolved' => false,
            'publisherName' => 'Publisher not identified',
            'tier' => 4,
            'tierLabel' => 'Unverified',
        ], $overrides));
    }

    public function test_reuters_and_msn_syndicated_copies_are_grouped_with_reuters_primary_and_msn_still_unverified(): void
    {
        $msn = $this->msnCopy();
        $reuters = $this->row();

        $grouped = (new StoryGrouper)->group([$msn, $reuters]);

        $this->assertCount(2, $grouped['sources']);
        $this->assertCount(1, $grouped['groups']);

        $group = $grouped['groups'][0];
        $this->assertSame('G1', $group['group_id']);
        $this->assertSame('S1', $group['primary_source_id']);
        $this->assertSame(['S1', 'S2'], $group['source_ids']);
        $this->assertSame(2, $group['source_count']);

        $primary = $grouped['sources'][0];
        $alternate = $grouped['sources'][1];
        $this->assertSame($reuters['url'], $primary['url']);
        $this->assertSame('S1', $primary['source_id']);
        $this->assertSame('G1', $primary['group_id']);
        $this->assertTrue($primary['is_group_primary']);

        $this->assertSame($msn['url'], $alternate['url']);
        $this->assertSame('S2', $alternate['source_id']);
        $this->assertSame('G1', $alternate['group_id']);
        $this->assertFalse($alternate['is_group_primary']);
        $this->assertSame(4, $alternate['tier']);
        $this->assertSame('Unverified', $alternate['tierLabel']);
        $this->assertFalse($alternate['publisherResolved']);
        $this->assertSame('Publisher not identified', $alternate['publisherName']);

        // Input arrays are never mutated.
        $this->assertArrayNotHasKey('group_id', $msn);
        $this->assertArrayNotHasKey('source_id', $reuters);
    }

    public function test_same_airport_and_date_different_events_are_not_grouped(): void
    {
        $strike = $this->row();
        $storm = $this->row([
            'title' => 'Amsterdam Schiphol Airport storm floods runway',
            'url' => 'https://www.reuters.com/world/ams-storm',
            'snippet' => 'Heavy storm flooding closed runway areas at AMS Amsterdam Airport Schiphol on 5 June 2026.',
        ]);

        $grouped = (new StoryGrouper)->group([$strike, $storm]);

        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
        $this->assertNotSame($grouped['sources'][0]['group_id'], $grouped['sources'][1]['group_id']);
        $this->assertTrue($grouped['sources'][0]['is_group_primary']);
        $this->assertTrue($grouped['sources'][1]['is_group_primary']);
    }

    public function test_official_source_and_reuters_report_are_never_fuzzy_grouped(): void
    {
        $official = $this->row([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => 'https://www.schiphol.nl/en/strike-update',
            'source' => 'Schiphol',
            'domain' => 'schiphol.nl',
            'publisherDomain' => 'schiphol.nl',
            'publisherName' => 'Schiphol',
            'tier' => 1,
            'tierLabel' => 'Official',
        ]);
        $reuters = $this->row();

        $grouped = (new StoryGrouper)->group([$official, $reuters]);

        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
        $this->assertSame('Official', $grouped['sources'][0]['tierLabel']);
        $this->assertTrue($grouped['sources'][0]['is_group_primary']);
        $this->assertSame('Reputable', $grouped['sources'][1]['tierLabel']);
        $this->assertTrue($grouped['sources'][1]['is_group_primary']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function braveCopy(array $overrides = []): array
    {
        return $this->row(array_merge([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => 'https://www.reuters.com/world/europe/ams-strike-2026-06-05/',
            'linkUrl' => 'https://www.reuters.com/world/europe/ams-strike-2026-06-05/',
            'source' => 'reuters.com',
            'domain' => 'www.reuters.com',
            'publisherDomain' => 'reuters.com',
            'publisherResolved' => true,
            'publisherName' => 'reuters.com',
            'snippet' => 'A walkout over pay grounded flights at Amsterdam Schiphol on Friday.',
            'engine' => 'Brave Search',
        ], $overrides));
    }

    public function test_google_news_redirect_and_brave_direct_url_group_across_engines_with_direct_link_primary(): void
    {
        $google = $this->row([
            'url' => 'https://news.google.com/rss/articles/reuters-ams-strike',
            'linkUrl' => 'https://news.google.com/rss/articles/reuters-ams-strike',
            'snippet' => 'Amsterdam Schiphol Airport strike disrupts flights Reuters',
            'engine' => 'Google News',
        ]);
        $brave = $this->braveCopy();

        $grouped = (new StoryGrouper)->group([$google, $brave]);

        $this->assertCount(1, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
        $group = $grouped['groups'][0];
        $this->assertSame(['S1', 'S2'], $group['source_ids']);
        $this->assertSame(2, $group['source_count']);

        // The direct publisher link is preferred as primary over the opaque
        // Google News redirect; both rows stay visible.
        $this->assertSame($brave['url'], $group['primary']['url']);
        $this->assertSame('S1', $group['primary']['source_id']);
        $this->assertSame('G1', $group['primary']['group_id']);
        $this->assertTrue($group['primary']['is_group_primary']);
        $this->assertSame($google['url'], $group['alternates'][0]['url']);
        $this->assertSame('S2', $group['alternates'][0]['source_id']);
        $this->assertFalse($group['alternates'][0]['is_group_primary']);
    }

    public function test_cross_engine_official_source_is_never_merged_with_news(): void
    {
        $official = $this->row([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => 'https://www.schiphol.nl/en/strike-update',
            'source' => 'Schiphol',
            'domain' => 'schiphol.nl',
            'publisherDomain' => 'schiphol.nl',
            'publisherName' => 'Schiphol',
            'tier' => 1,
            'tierLabel' => 'Official',
            'engine' => 'Google News',
        ]);
        $brave = $this->braveCopy();

        $grouped = (new StoryGrouper)->group([$official, $brave]);

        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
        $this->assertSame('Official', $grouped['sources'][0]['tierLabel']);
        $this->assertSame('Reputable', $grouped['sources'][1]['tierLabel']);
        $this->assertTrue($grouped['sources'][0]['is_group_primary']);
        $this->assertTrue($grouped['sources'][1]['is_group_primary']);
    }

    public function test_undated_brave_result_does_not_group_with_dated_copy_unless_text_is_exact(): void
    {
        $grouper = new StoryGrouper;
        $dated = $this->row();

        $undatedDifferentSnippet = $this->braveCopy([
            'date' => null,
        ]);
        $grouped = $grouper->group([$dated, $undatedDifferentSnippet]);
        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);

        $undatedExactText = $this->braveCopy([
            'date' => null,
            'snippet' => $dated['snippet'],
        ]);
        $grouped = $grouper->group([$dated, $undatedExactText]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
    }

    public function test_same_engine_rows_with_same_headline_but_different_description_stay_separate(): void
    {
        $google = $this->row([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'snippet' => 'Amsterdam Schiphol Airport strike disrupts flights Reuters',
            'engine' => 'Google News',
        ]);
        $sameEngine = $this->row([
            'title' => 'Amsterdam Schiphol Airport strike disrupts flights',
            'url' => 'https://www.reuters.com/world/europe/ams-strike-live/',
            'linkUrl' => 'https://www.reuters.com/world/europe/ams-strike-live/',
            'snippet' => 'Follow live updates from Amsterdam Schiphol as the walkout continues.',
            'engine' => 'Google News',
            'date' => '2026-06-06',
        ]);

        $grouped = (new StoryGrouper)->group([$google, $sameEngine]);

        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
    }

    public function test_reuters_and_ap_independent_reports_are_not_grouped(): void
    {
        $reuters = $this->row();
        $ap = $this->row([
            'title' => 'Schiphol strike grounds flights in Amsterdam',
            'url' => 'https://apnews.com/article/schiphol-strike',
            'source' => 'Associated Press',
            'domain' => 'apnews.com',
            'publisherDomain' => 'apnews.com',
            'publisherName' => 'Associated Press',
            'snippet' => 'A strike at AMS Amsterdam Airport Schiphol grounded flights on 5 June 2026.',
        ]);

        $grouped = (new StoryGrouper)->group([$reuters, $ap]);

        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
        $this->assertSame('G1', $grouped['sources'][0]['group_id']);
        $this->assertSame('G2', $grouped['sources'][1]['group_id']);
    }

    public function test_source_ids_are_stable_and_do_not_depend_on_input_order_within_a_group(): void
    {
        $grouper = new StoryGrouper;
        $reuters = $this->row();
        $msn = $this->msnCopy();

        $first = $grouper->group([$reuters, $msn]);
        $again = $grouper->group([$reuters, $msn]);
        $reversed = $grouper->group([$msn, $reuters]);

        foreach ([$first, $again, $reversed] as $grouped) {
            $this->assertSame(['S1', 'S2'], array_column($grouped['sources'], 'source_id'));
            $this->assertSame([$reuters['url'], $msn['url']], array_column($grouped['sources'], 'url'));
            $this->assertSame(['G1', 'G1'], array_column($grouped['sources'], 'group_id'));
            $this->assertSame(['S1', 'S2'], $grouped['groups'][0]['source_ids']);
        }

        $this->assertSame($first, $again);
    }

    public function test_primary_selection_prefers_earliest_date_then_resolved_publisher_then_url(): void
    {
        $grouper = new StoryGrouper;

        $reprint = $this->row([
            'url' => 'https://www.reuters.com/reprint',
            'date' => '2026-06-06',
        ]);
        $original = $this->row([
            'url' => 'https://www.reuters.com/original',
            'date' => '2026-06-05',
        ]);
        $grouped = $grouper->group([$reprint, $original]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertSame($original['url'], $grouped['sources'][0]['url']);

        // Resolved tier-4 publisher must beat an unresolved platform row of
        // the same tier (platform rows never become primary over a publisher).
        $resolvedUnknown = $this->row([
            'url' => 'https://unknown-news.example/story',
            'source' => 'Unknown News',
            'domain' => 'unknown-news.example',
            'publisherDomain' => 'unknown-news.example',
            'publisherName' => 'Unknown News',
            'tier' => 4,
            'tierLabel' => 'Unverified',
        ]);
        $msn = $this->msnCopy();
        $grouped = $grouper->group([$msn, $resolvedUnknown]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertSame($resolvedUnknown['url'], $grouped['sources'][0]['url']);
        $this->assertTrue($grouped['sources'][0]['publisherResolved']);
        $this->assertFalse($grouped['sources'][1]['publisherResolved']);

        $b = $this->row(['url' => 'https://www.reuters.com/b-story']);
        $a = $this->row(['url' => 'https://www.reuters.com/a-story']);
        $grouped = $grouper->group([$b, $a]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertSame($a['url'], $grouped['sources'][0]['url']);
    }

    public function test_missing_dates_only_group_when_normalized_title_and_snippet_are_exact(): void
    {
        $grouper = new StoryGrouper;

        $dated = $this->row();
        $undatedExact = $this->msnCopy(['date' => null]);
        $grouped = $grouper->group([$dated, $undatedExact]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);

        $undatedDifferentText = $this->msnCopy([
            'date' => null,
            'snippet' => 'Flights at AMS Amsterdam Airport Schiphol were cancelled amid a staff walkout on 5 June 2026, according to the airport.',
        ]);
        $grouped = $grouper->group([$dated, $undatedDifferentText]);
        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
    }

    public function test_url_normalization_groups_tracking_variants_but_not_distinct_opaque_google_news_urls(): void
    {
        $grouper = new StoryGrouper;

        $tracked = $this->row([
            'title' => 'Syndicated headline one',
            'snippet' => 'Different wording for the same link target.',
            'url' => 'https://www.reuters.com/world/ams-strike/?utm_source=google&utm_medium=rss&id=42#top',
        ]);
        $plain = $this->row([
            'title' => 'Syndicated headline two',
            'snippet' => 'Another wording entirely.',
            'url' => 'http://reuters.com/world/ams-strike?id=42&utm_campaign=daily',
        ]);
        $grouped = $grouper->group([$tracked, $plain]);
        $this->assertCount(1, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);

        $opaqueA = $this->row([
            'title' => 'Google redirect story alpha',
            'snippet' => 'Alpha snippet about runway works at a regional airfield.',
            'url' => 'https://news.google.com/rss/articles/opaque-alpha',
        ]);
        $opaqueB = $this->row([
            'title' => 'Google redirect story beta',
            'snippet' => 'Beta snippet about a completely separate cargo dispute.',
            'url' => 'https://news.google.com/rss/articles/opaque-beta',
        ]);
        $grouped = $grouper->group([$opaqueA, $opaqueB]);
        $this->assertCount(2, $grouped['groups']);
        $this->assertCount(2, $grouped['sources']);
    }
}
