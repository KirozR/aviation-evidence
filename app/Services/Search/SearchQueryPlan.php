<?php

namespace App\Services\Search;

use Carbon\Carbon;

/**
 * Query-planning values derived from a parsed SearchIntent: event terms,
 * date range and (only when the question asked about other airports) a
 * country-scope probe target. Engines receive it as an optional argument so
 * the legacy fixed queries keep working unchanged.
 */
class SearchQueryPlan
{
    /**
     * @param  list<string>  $eventTypes
     * @param  list<string>  $terms  Search terms mapped from event types.
     */
    public function __construct(
        public readonly array $eventTypes = [],
        public readonly array $terms = [],
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly ?string $probeCountryName = null,
    ) {}

    public static function fromIntent(SearchIntent $intent): self
    {
        $hasAirport = $intent->airports !== [];
        $wantsProbe = $hasAirport
            && $intent->scopeQuestion === 'other_airports'
            && $intent->countryName !== null
            && $intent->countryName !== '';

        return new self(
            eventTypes: $intent->eventTypes,
            terms: self::termsFor($intent->eventTypes),
            dateFrom: $intent->dateFrom,
            dateTo: $intent->dateTo,
            probeCountryName: $wantsProbe ? $intent->countryName : null,
        );
    }

    /**
     * @param  list<string>  $eventTypes
     * @return list<string>
     */
    public static function termsFor(array $eventTypes): array
    {
        $map = [
            'strike' => 'strike',
            'atc' => 'air traffic control',
            'weather' => 'weather',
            'closure' => 'closure',
            'security' => 'security',
            'political' => 'protest',
            'technical' => 'technical',
            'disruption' => 'disruption cancelled flights',
        ];

        $terms = [];
        foreach ($eventTypes as $type) {
            if (isset($map[$type])) {
                $terms[] = $map[$type];
            }
        }

        return array_values(array_unique($terms));
    }

    public function withoutProbe(): self
    {
        return new self(
            eventTypes: $this->eventTypes,
            terms: $this->terms,
            dateFrom: $this->dateFrom,
            dateTo: $this->dateTo,
            probeCountryName: null,
        );
    }

    public function hasProbe(): bool
    {
        return $this->probeCountryName !== null && $this->probeCountryName !== '';
    }

    /**
     * Google News date operator: after:dateFrom before:dateTo+1 day
     * ("before" is exclusive). Empty when the question had no date.
     */
    public function dateSuffix(): string
    {
        if ($this->dateFrom === null || $this->dateFrom === '') {
            return '';
        }

        $to = $this->dateTo ?: $this->dateFrom;
        $before = Carbon::parse($to)->addDay()->toDateString();

        return " after:{$this->dateFrom} before:{$before}";
    }
}
