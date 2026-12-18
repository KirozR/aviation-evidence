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
     * Rebuild an intent from its cached/plain-array form. Used to restore a
     * report after an approval validation failure without re-running the
     * parser or the live search.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $airports = [];
        foreach ((array) ($data['airports'] ?? []) as $airport) {
            if (is_array($airport)) {
                $airports[] = $airport;
            }
        }

        $dateOptions = [];
        foreach ((array) ($data['dateOptions'] ?? []) as $option) {
            if (is_array($option)) {
                $dateOptions[] = $option;
            }
        }

        $stringList = static function (mixed $value): array {
            return array_values(array_map(
                'strval',
                array_filter((array) $value, 'is_scalar')
            ));
        };

        return new self(
            question: (string) ($data['question'] ?? ''),
            airports: $airports,
            countryCode: isset($data['countryCode']) ? (string) $data['countryCode'] : null,
            countryName: isset($data['countryName']) ? (string) $data['countryName'] : null,
            dateFrom: isset($data['dateFrom']) ? (string) $data['dateFrom'] : null,
            dateTo: isset($data['dateTo']) ? (string) $data['dateTo'] : null,
            dateAmbiguous: (bool) ($data['dateAmbiguous'] ?? false),
            dateOptions: $dateOptions,
            eventTypes: $stringList($data['eventTypes'] ?? []),
            scopeQuestion: isset($data['scopeQuestion']) ? (string) $data['scopeQuestion'] : null,
            assumptions: $stringList($data['assumptions'] ?? []),
            clarifications: $stringList($data['clarifications'] ?? []),
            pending: is_array($data['pending'] ?? null) ? $data['pending'] : [],
        );
    }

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
