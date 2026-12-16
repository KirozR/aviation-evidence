<?php

namespace App\Services\Search;

/**
 * Immutable criteria describing what a live-search result must match.
 */
class FilterCriteria
{
    /**
     * @param  list<string>  $countryAirportCodes
     * @param  list<string>  $metroAirportCodes
     */
    public function __construct(
        public string $code,
        public string $airportName,
        public ?string $city,
        public ?string $countryName,
        public ?string $date,
        public bool $countryMode,
        public array $countryAirportCodes = [],
        public array $metroAirportCodes = [],
    ) {}
}
