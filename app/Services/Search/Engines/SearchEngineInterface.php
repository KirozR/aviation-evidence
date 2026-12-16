<?php

namespace App\Services\Search\Engines;

/**
 * Seam for live-search retrieval adapters. Every adapter returns plain arrays
 * (cache-safe) with title/url/source/domain/snippet/date/engine keys.
 */
interface SearchEngineInterface
{
    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string}>
     */
    public function search(
        string $corePhrase,
        string $code,
        ?string $date,
        ?string $countryName,
        bool $countryMode
    ): array;

    public function getName(): string;
}
