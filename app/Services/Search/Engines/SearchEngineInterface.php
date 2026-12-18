<?php

namespace App\Services\Search\Engines;

use App\Services\Search\SearchQueryPlan;

/**
 * Seam for live-search retrieval adapters. Every adapter returns plain arrays
 * (cache-safe) with title/url/source/domain/snippet/date/engine keys.
 *
 * The optional $plan carries natural-language query planning (event terms,
 * date range, probe target). When null, adapters keep their legacy fixed
 * queries so existing structured searches are unchanged.
 *
 * The optional $timeoutSeconds caps each network timeout to the caller's
 * remaining wall-clock budget so a multi-engine search stays bounded.
 */
interface SearchEngineInterface
{
    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string, scopeProbe?: bool}>
     */
    public function search(
        string $corePhrase,
        string $code,
        ?string $date,
        ?string $countryName,
        bool $countryMode,
        ?SearchQueryPlan $plan = null,
        ?int $timeoutSeconds = null
    ): array;

    public function getName(): string;
}
