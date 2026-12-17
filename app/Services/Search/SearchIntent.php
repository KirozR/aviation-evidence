<?php

namespace App\Services\Search;

/**
 * Structured, deterministic interpretation of a natural-language Live
 * Search question. Plain-array convertible so it can be cached with the
 * payload and rendered by Blade. Nothing here talks to an LLM.
 */
class SearchIntent
{
    /**
     * @param  list<array{iata: string, name: string, city: ?string, countryCode: ?string, countryName: ?string}>  $airports
     * @param  list<array{date_from: string, date_to: string, label: string, convention: string}>  $dateOptions
     * @param  list<string>  $eventTypes
     * @param  list<string>  $assumptions
     * @param  list<string>  $clarifications  Human-readable reasons the question cannot be searched yet.
     * @param  array<string, mixed>  $pending  Structured clarification choices (date options, airport options, unknown code).
     */
    public function __construct(
        public readonly string $question = '',
        public readonly array $airports = [],
        public readonly ?string $countryCode = null,
        public readonly ?string $countryName = null,
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly bool $dateAmbiguous = false,
        public readonly array $dateOptions = [],
        public readonly array $eventTypes = [],
        public readonly ?string $scopeQuestion = null,
        public readonly array $assumptions = [],
        public readonly array $clarifications = [],
        public readonly array $pending = [],
    ) {}

    /**
     * @return array{iata: string, name: string, city: ?string, countryCode: ?string, countryName: ?string}|null
     */
    public function primaryAirport(): ?array
    {
        return $this->airports[0] ?? null;
    }

    public function hasAirportTarget(): bool
    {
        return $this->airports !== [];
    }

    public function isCountryOnly(): bool
    {
        return $this->airports === [] && $this->countryCode !== null;
    }

    public function hasTarget(): bool
    {
        return $this->airports !== [] || $this->countryCode !== null;
    }

    public function needsClarification(): bool
    {
        return $this->clarifications !== [];
    }

    public function canSearch(): bool
    {
        return $this->hasTarget() && ! $this->needsClarification() && ! $this->dateAmbiguous;
    }

    /**
     * Canonical cache key material: normalized targets, dates, event types,
     * scope question. Wording that produces the same intent shares the cache.
     *
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        $codes = array_map(fn ($a) => $a['iata'], $this->airports);
        sort($codes);
        $eventTypes = $this->eventTypes;
        sort($eventTypes);

        return [
            'airports' => $codes,
            'country' => $this->countryCode,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'event_types' => $eventTypes,
            'scope_question' => $this->scopeQuestion,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'question' => $this->question,
            'airports' => $this->airports,
            'countryCode' => $this->countryCode,
            'countryName' => $this->countryName,
            'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo,
            'dateAmbiguous' => $this->dateAmbiguous,
            'dateOptions' => $this->dateOptions,
            'eventTypes' => $this->eventTypes,
            'scopeQuestion' => $this->scopeQuestion,
            'assumptions' => $this->assumptions,
            'clarifications' => $this->clarifications,
            'pending' => $this->pending,
        ];
    }
}
