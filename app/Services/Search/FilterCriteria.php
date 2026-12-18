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
     * @param  list<string>  $regionAliases  Regional names for the airport's metro area (e.g. "DMV" for Washington DC airports)
     * @param  list<string>  $eventTypes  Event categories asked for (strike, atc, weather, ...); empty means any category.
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
        public array $regionAliases = [],
        public ?string $dateTo = null,
        public array $eventTypes = [],
    ) {}
}
