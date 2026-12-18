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
     * @param  list<array<string, mixed>>  $displayOnlyResults  Brave/display-only rows; never cached or stored
     * @param  list<array<string, mixed>>  $displayOnlyProbeResults
     * @param  array<string, int>  $displayOnlyPerEngine
     * @param  array<string, int>  $filteredOutReasons  Reason counts for filtered candidates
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
        public array $filteredOutReasons,
        public array $localEvents,
        public array $analysis,
        public string $searchedAt,
        public ?array $intent = null,
        public ?array $report = null,
        public ?array $scopeProbe = null,
        public ?string $question = null,
        public array $displayOnlyResults = [],
        public array $displayOnlyProbeResults = [],
        public array $displayOnlyPerEngine = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // Display-only rows are part of the live response only. Callers
        // must never put them in the 30-minute cache or report tokens.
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
            'filteredOutReasons' => $this->filteredOutReasons,
            'localEvents' => $this->localEvents,
            'analysis' => $this->analysis,
            'searchedAt' => $this->searchedAt,
            'intent' => $this->intent,
            'report' => $this->report,
            'scopeProbe' => $this->scopeProbe,
            'question' => $this->question,
            // Display-only fields are intentionally excluded from cache/tokens.
            // Access via: displayOnlyResults, displayOnlyProbeResults, displayOnlyPerEngine
        ];
    }

    /**
     * Full payload including display-only rows for the live response.
     * This is never cached or stored in tokens per Brave terms-compliance.
     * Display-only rows are merged into 'results' for display but kept separate
     * in displayOnlyResults for clarity and cache safety.
     *
     * @return array<string, mixed>
     */
    public function toLiveArray(): array
    {
        // Merge display-only results into the main results array for display.
        // They are tagged with displayOnly=true and saveable=false for the view
        // to show the proper notice and disable save actions.
        $mergedResults = array_merge(
            $this->results,
            array_values($this->displayOnlyResults),
            array_values($this->displayOnlyProbeResults)
        );

        return array_merge(
            $this->toArray(),
            [
                'results' => $mergedResults,
                'totalFound' => count($mergedResults),
                'displayOnlyResults' => array_values($this->displayOnlyResults),
                'displayOnlyProbeResults' => array_values($this->displayOnlyProbeResults),
                'displayOnlyPerEngine' => $this->displayOnlyPerEngine,
            ]
        );
    }
}
