<?php

namespace App\Services\Search;

/**
 * Typed live-search result payload. toArray() yields the plain-array shape
 * cached for 30 minutes and rendered by the Blade views (cache-safe).
 */
class LiveSearchPayload
{
    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<string, int>  $perEngine
     * @param  array<string, string>  $engineErrors
     * @param  array<int, array<string, mixed>>  $localEvents
     * @param  array<string, mixed>  $analysis
     * @param  array<string, mixed>|null  $intent
     * @param  array<string, mixed>|null  $report
     * @param  list<array<string, mixed>>|null  $scopeProbe
     */
    public function __construct(
        public string $airportCode,
        public string $airportName,
        public ?string $countryCode,
        public ?string $countryName,
        public bool $countryMode,
        public ?string $date,
        public array $results,
        public int $totalFound,
        public array $perEngine,
        public array $engineErrors,
        public int $filteredOutCount,
        public array $localEvents,
        public array $analysis,
        public string $searchedAt,
        public ?array $intent = null,
        public ?array $report = null,
        public ?array $scopeProbe = null,
        public ?string $question = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'airportCode' => $this->airportCode,
            'airportName' => $this->airportName,
            'countryCode' => $this->countryCode,
            'countryName' => $this->countryName,
            'countryMode' => $this->countryMode,
            'date' => $this->date,
            'results' => $this->results,
            'totalFound' => $this->totalFound,
            'perEngine' => $this->perEngine,
            'engineErrors' => $this->engineErrors,
            'filteredOutCount' => $this->filteredOutCount,
            'localEvents' => $this->localEvents,
            'analysis' => $this->analysis,
            'searchedAt' => $this->searchedAt,
            'intent' => $this->intent,
            'report' => $this->report,
            'scopeProbe' => $this->scopeProbe,
            'question' => $this->question,
        ];
    }
}
