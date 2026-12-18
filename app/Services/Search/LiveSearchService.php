<?php

namespace App\Services\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use App\Services\Research\PerplexityDecider;
use App\Services\Search\Engines\BraveSearchEngine;
use App\Services\Search\Engines\GoogleNewsRssEngine;
use App\Services\Search\Engines\GoogleProgrammableSearchEngine;
use App\Services\Search\Engines\SearchEngineInterface;
use App\Services\Search\Engines\SearXngEngine;
use App\Services\Search\Engines\TavilySearchEngine;
use Illuminate\Support\Facades\Cache;

/**
 * Live, key-less web search for disruption evidence at an airport
 * (airport mode) or country-wide (country mode: no airport, a country
 * is searched instead).
 *
 * This module is the deep seam: retrieve via SearchEngineInterface adapters
 * (Google News RSS always; SearXNG, Brave Search, Tavily and the deprecated
 * Google Programmable Search when configured), verify/rank via ResultFilterer +
 * SourceTierEvaluator, summarize via AnalysisGenerator, and merge with the
 * local EoC database. Engine failures and deadline skips are reported, not
 * hidden. Payloads contain plain arrays only (cache-safe). Wikipedia was
 * removed by product decision; Bing News RSS / GDELT / DuckDuckGo were
 * tested and rejected (see git history).
 */
class LiveSearchService
{
    private const CacheMinutes = 30;

    /**
     * Hard wall-clock budget (seconds) for retrieving results across all
     * engines in one request. Each engine's HTTP timeout is clamped to the
     * remaining budget; engines that cannot start with at least
     * MinimumEngineSeconds left are skipped and reported honestly.
     */
    private const SearchBudgetSeconds = 15;

    private const MinimumEngineSeconds = 2;

    /**
     * @param  iterable<SearchEngineInterface>|null  $engines
     */
    public function __construct(
        protected ?PerplexityDecider $decider = null,
        protected ?iterable $engines = null,
        protected ?SourceTierEvaluator $tierEvaluator = null,
        protected ?ResultFilterer $filterer = null,
        protected ?AnalysisGenerator $analyzer = null,
        protected ?MetroClusterResolver $metroClusters = null,
        protected ?ResearchReportBuilder $reportBuilder = null,
        protected ?ReportTokenStore $reportTokens = null,
        protected ?AiReportSynthesizer $aiSynthesizer = null,
    ) {
        $this->decider ??= app(PerplexityDecider::class);
        $this->tierEvaluator ??= new SourceTierEvaluator;
        $this->metroClusters ??= new MetroClusterResolver;
        $this->filterer ??= new ResultFilterer($this->tierEvaluator);
        $this->analyzer ??= new AnalysisGenerator($this->decider);
        $this->engines ??= $this->defaultEngines();
        $this->reportBuilder ??= new ResearchReportBuilder;
        $this->reportTokens ??= app(ReportTokenStore::class);
        $this->aiSynthesizer ??= app(AiReportSynthesizer::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function search(string $airportCode = '', ?string $date = null, bool $refresh = false, ?string $countryCode = null): array
    {
        $code = strtoupper(trim($airportCode));
        $countryMode = $code === '';
        $cacheKey = $this->structuredCacheKey($code, $date, $countryCode);

        if (! $refresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $context = $this->resolveContext($code, $countryMode, $countryCode);
        $airport = $context['airport'];
        $country = $context['country'];
        $countryName = $context['countryName'];
        $airportName = $context['airportName'];
        $corePhrase = $context['corePhrase'];
        $countryAirportCodes = $context['countryAirportCodes'];
        $metroAirportCodes = $context['metroAirportCodes'];

        $localEvents = $this->localEvents($code, $date, $airport, $country, $metroAirportCodes);

        $results = [];
        $perEngine = [];
        $displayOnlyPerEngine = [];
        foreach ($this->engines as $engine) {
            $perEngine[$engine->getName()] = 0;
            $displayOnlyPerEngine[$engine->getName()] = 0;
        }

        $engineRun = $this->runEngines(function (SearchEngineInterface $engine, int $timeout) use ($corePhrase, $code, $date, $countryName, $countryMode): array {
            return $engine->search($corePhrase, $code, $date, $countryName, $countryMode, null, $timeout);
        });
        $errors = $engineRun['errors'];

        // Brave/display-only rows are shown in the live response only: they
        // are filtered/ranked separately and never cached, counted as evidence
        // or stored in reports. Same-story duplicates from Google News stay
        // the saveable copy; the Brave copy is marked display-only.
        [$saveableRaw, $displayOnlyRaw] = $this->splitDisplayOnly($engineRun['results']);
        $hasDisplayOnlyRaw = $displayOnlyRaw !== [];

        $criteria = new FilterCriteria(
            code: $code,
            airportName: $airportName,
            city: $airport?->city,
            countryName: $countryName,
            date: $date,
            countryMode: $countryMode,
            countryAirportCodes: $countryAirportCodes,
            metroAirportCodes: $metroAirportCodes,
            regionAliases: $context['regionAliases'],
        );
        $saveableDeduped = $this->filterer->dedupe($saveableRaw);
        $displayOnlyDeduped = $this->filterer->dedupe($displayOnlyRaw);
        [$filtered, $saveableReasons] = $this->filterer->filterWithReasons($saveableDeduped, $criteria);
        [$displayOnlyFiltered, $displayOnlyReasons] = $this->filterer->filterWithReasons($displayOnlyDeduped, $criteria);
        $displayOnlyFiltered = $this->finalizeDisplayOnly($displayOnlyFiltered);
        $filteredOut = (count($saveableDeduped) - count($filtered))
            + (count($displayOnlyDeduped) - count($displayOnlyFiltered));

        // Aggregate filtering reasons (simple summary, not exposing weak sources)
        $aggregatedReasons = $this->aggregateReasons($saveableReasons, $displayOnlyReasons);

        $results = $filtered;

        foreach ($results as $result) {
            $perEngine[$result['engine']] = ($perEngine[$result['engine']] ?? 0) + 1;
        }
        foreach ($displayOnlyFiltered as $result) {
            $displayOnlyPerEngine[$result['engine']] = ($displayOnlyPerEngine[$result['engine']] ?? 0) + 1;
        }

        $payload = new LiveSearchPayload(
            airportCode: $code,
            airportName: $airportName,
            countryCode: $country?->code,
            countryName: $countryName,
            countryMode: $countryMode,
            date: $date,
            results: $results,
            totalFound: count($results),
            perEngine: $perEngine,
            engineErrors: $errors,
            filteredOutCount: $filteredOut,
            filteredOutReasons: $aggregatedReasons,
            localEvents: $localEvents,
            analysis: $this->analyzer->generate($results, $localEvents, $code, $date, $filteredOut, $countryName, $countryMode),
            searchedAt: now()->toDateTimeString(),
            displayOnlyResults: $displayOnlyFiltered,
            displayOnlyPerEngine: $displayOnlyPerEngine,
        );

        $payloadArray = $payload->toArray();
        $payloadLive = $payload->toLiveArray();

        if (! $hasDisplayOnlyRaw) {
            Cache::put($cacheKey, $payloadArray, now()->addMinutes(self::CacheMinutes));
        }

        // Return full live response including display-only rows (never cached).
        // The view needs display-only fields for Brave results.
        return $payloadLive;
    }

    /**
     * Cache key for a structured airport/country search: query parameters
     * plus the enabled-engine configuration signature.
     */
    public function structuredCacheKey(string $airportCode = '', ?string $date = null, ?string $countryCode = null): string
    {
        return 'live-search:v10:'.sha1(strtoupper(trim($airportCode)).'|'.strtoupper(trim((string) $countryCode)).'|'.($date ?? 'all').'|'.$this->engineSignature());
    }

    /**
     * Natural-language question search: deterministic intent → planned live
     * retrieval → verification → source-bound report. The report is cached
     * by canonical intent (same target/dates/events/scope share a cache
     * entry regardless of wording). Nothing is saved to EoC here.
     *
     * @return array<string, mixed>
     */
    public function searchQuestion(SearchIntent $intent, bool $refresh = false, ?int $userId = null): array
    {
        if (! $intent->canSearch()) {
            return $this->clarificationPayload($intent);
        }

        $cacheKey = $this->questionCacheKey($intent);
        if (! $refresh && Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                // Wording may differ while the canonical intent is shared.
                $cached['question'] = $intent->question;
                $cached['intent'] = $intent->toArray();

                return $this->attachReportToken($cached, $intent, $userId);
            }
        }

        $primaryAirport = $intent->primaryAirport();
        $code = strtoupper((string) ($primaryAirport['iata'] ?? ''));
        $countryMode = $code === '';
        $countryCode = $intent->countryCode;
        $dateFrom = $intent->dateFrom;
        $dateTo = $intent->dateTo;

        $context = $this->resolveContext($code, $countryMode, $countryCode);
        $airport = $context['airport'];
        $country = $context['country'];
        $countryName = $context['countryName'];
        $airportName = $context['airportName'];

        $plan = SearchQueryPlan::fromIntent($intent);
        $localEvents = $this->localEvents($code, $dateFrom, $airport, $country, $context['metroAirportCodes'], $dateTo);

        $rawPrimary = [];
        $rawProbe = [];
        $rawPrimaryDisplayOnly = [];
        $rawProbeDisplayOnly = [];
        $perEngine = [];
        $displayOnlyPerEngine = [];
        foreach ($this->engines as $engine) {
            $perEngine[$engine->getName()] = 0;
            $displayOnlyPerEngine[$engine->getName()] = 0;
        }

        $engineRun = $this->runEngines(function (SearchEngineInterface $engine, int $timeout) use ($context, $code, $dateFrom, $countryName, $countryMode, $plan): array {
            return $engine->search($context['corePhrase'], $code, $dateFrom, $countryName, $countryMode, $plan, $timeout);
        });
        $errors = $engineRun['errors'];

        foreach ($engineRun['results'] as $result) {
            $isProbe = ! empty($result['scopeProbe']);
            $isDisplayOnly = DisplayOnlySources::isDisplayOnlyRow($result);
            if ($isProbe) {
                if ($isDisplayOnly) {
                    $rawProbeDisplayOnly[] = $result;
                } else {
                    $rawProbe[] = $result;
                }
            } elseif ($isDisplayOnly) {
                $rawPrimaryDisplayOnly[] = $result;
            } else {
                $rawPrimary[] = $result;
            }
        }
        $hasDisplayOnlyRaw = $rawPrimaryDisplayOnly !== [] || $rawProbeDisplayOnly !== [];

        $criteria = new FilterCriteria(
            code: $code,
            airportName: $airportName,
            city: $airport?->city,
            countryName: $countryName,
            date: $dateFrom,
            countryMode: $countryMode,
            countryAirportCodes: $context['countryAirportCodes'],
            metroAirportCodes: $context['metroAirportCodes'],
            regionAliases: $context['regionAliases'],
            dateTo: $dateTo,
            eventTypes: $intent->eventTypes,
        );
        $primaryDeduped = $this->filterer->dedupe($rawPrimary);
        [$filtered, $primaryReasons] = $this->filterer->filterWithReasons($primaryDeduped, $criteria);
        $filteredOut = count($primaryDeduped) - count($filtered);

        // Display-only rows (Brave Search) are filtered by the same criteria
        // for the live response, but never enter report counts, confidence,
        // AI synthesis, report tokens or the cache.
        $displayOnlyDeduped = $this->filterer->dedupe($rawPrimaryDisplayOnly);
        [$displayOnlyFiltered, $displayOnlyReasons] = $this->filterer->filterWithReasons($displayOnlyDeduped, $criteria);
        $displayOnlyFiltered = $this->finalizeDisplayOnly($displayOnlyFiltered);

        // Aggregate filtering reasons (simple summary, not exposing weak sources)
        $aggregatedReasons = $this->aggregateReasons($primaryReasons, $displayOnlyReasons);

        foreach ($filtered as $result) {
            $perEngine[$result['engine']] = ($perEngine[$result['engine']] ?? 0) + 1;
        }
        foreach ($displayOnlyFiltered as $result) {
            $displayOnlyPerEngine[$result['engine']] = ($displayOnlyPerEngine[$result['engine']] ?? 0) + 1;
        }

        // Country-scope probe: context only, deduped against primary URLs and
        // never treated as primary evidence.
        $probeFiltered = [];
        $probeFilteredDisplayOnly = [];
        if ($plan->hasProbe()) {
            $primaryUrls = [];
            foreach ($rawPrimary as $result) {
                $key = rtrim(trim((string) ($result['url'] ?? '')), '/');
                if ($key !== '') {
                    $primaryUrls[$key] = true;
                }
            }
            $probeCandidates = array_values(array_filter($rawProbe, function ($result) use ($primaryUrls) {
                $key = rtrim(trim((string) ($result['url'] ?? '')), '/');

                return $key !== '' && ! isset($primaryUrls[$key]);
            }));
            $probeDeduped = $this->filterer->dedupe($probeCandidates);
            $probeAirportCodes = $country
                ? Airport::where('country_id', $country->id)->pluck('iata_code')->all()
                : [];
            $probeCriteria = new FilterCriteria(
                code: '',
                airportName: (string) $countryName,
                city: null,
                countryName: $countryName,
                date: $dateFrom,
                countryMode: true,
                countryAirportCodes: $probeAirportCodes,
                dateTo: $dateTo,
                eventTypes: $intent->eventTypes,
            );
            $probeFiltered = $this->filterer->filter($probeDeduped, $probeCriteria);
            foreach ($probeFiltered as &$probeResult) {
                $probeResult['scopeProbe'] = true;
                $probeResult['isPrimaryEvidence'] = false;
            }
            unset($probeResult);

            $probeDisplayOnlyDeduped = $this->filterer->dedupe($rawProbeDisplayOnly);
            $probeFilteredDisplayOnly = $this->finalizeDisplayOnly(
                $this->filterer->filter($probeDisplayOnlyDeduped, $probeCriteria),
                true
            );
            foreach ($probeFilteredDisplayOnly as $probeResult) {
                $displayOnlyPerEngine[$probeResult['engine']] = ($displayOnlyPerEngine[$probeResult['engine']] ?? 0) + 1;
            }
        }

        $report = $this->reportBuilder->build(
            intent: $intent,
            results: $filtered,
            localEvents: $localEvents,
            probeResults: $probeFiltered,
            engineErrors: $errors,
            probeSearched: $plan->hasProbe(),
            filteredOut: $filteredOut,
            displayOnlyResults: array_merge($displayOnlyFiltered, $probeFilteredDisplayOnly),
        );
        $report['ai_synthesis'] = $this->aiSynthesizer->synthesize($intent, $report);

        $payload = new LiveSearchPayload(
            airportCode: $code,
            airportName: $airportName,
            countryCode: $country?->code,
            countryName: $countryName,
            countryMode: $countryMode,
            date: $dateFrom,
            results: $filtered,
            totalFound: count($filtered),
            perEngine: $perEngine,
            engineErrors: $errors,
            filteredOutCount: $filteredOut,
            filteredOutReasons: $aggregatedReasons,
            localEvents: $localEvents,
            analysis: [],
            searchedAt: now()->toDateTimeString(),
            intent: $intent->toArray(),
            report: $report,
            scopeProbe: $probeFiltered,
            question: $intent->question,
            displayOnlyResults: $displayOnlyFiltered,
            displayOnlyProbeResults: $probeFilteredDisplayOnly,
            displayOnlyPerEngine: $displayOnlyPerEngine,
        );

        $payloadArray = $payload->toArray();
        if (! $hasDisplayOnlyRaw) {
            Cache::put($cacheKey, $payloadArray, now()->addMinutes(self::CacheMinutes));
        }

        // Return full live response including display-only rows (never cached).
        // attachReportToken expects the cache-safe array for token building.
        return $this->attachReportToken($payload, $intent, $userId);
    }

    /**
     * Cache key for a natural-language question report: canonical intent
     * plus the enabled-engine configuration signature.
     */
    public function questionCacheKey(SearchIntent $intent): string
    {
        return 'live-search:v12:question:'.sha1((string) json_encode($intent->canonical()).'|'.$this->engineSignature());
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function splitDisplayOnly(array $rows): array
    {
        $saveable = [];
        $displayOnly = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (DisplayOnlySources::isDisplayOnlyRow($row)) {
                $displayOnly[] = $row;
            } else {
                $saveable[] = $row;
            }
        }

        return [$saveable, $displayOnly];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function finalizeDisplayOnly(array $rows, bool $probe = false): array
    {
        $rows = array_values($rows);
        foreach ($rows as &$row) {
            $row['displayOnly'] = true;
            $row['saveable'] = false;
            $row['displayOnlyNotice'] = DisplayOnlySources::BraveNotice;
            $row['isPrimaryEvidence'] = false;
            if ($probe) {
                $row['scopeProbe'] = true;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Run all configured engines sequentially under one hard wall-clock
     * budget. The remaining budget is passed to each adapter as a timeout
     * cap; an engine that cannot start with at least MinimumEngineSeconds
     * left is skipped and reported as an engine error instead of running
     * past the deadline. Exceptions are recorded per engine, never hidden.
     *
     * @param  callable(SearchEngineInterface, int): array<int, array<string, mixed>>  $search
     * @return array{results: list<array<string, mixed>>, errors: array<string, string>}
     */
    private function runEngines(callable $search): array
    {
        $budget = max(1, (int) config('services.live_search.search_budget_seconds', self::SearchBudgetSeconds));
        $startedAt = microtime(true);
        $results = [];
        $errors = [];

        foreach ($this->engines as $engine) {
            $engineName = $engine->getName();
            $displayOnlyEngine = DisplayOnlySources::isDisplayOnlyEngine($engine);
            $remaining = $budget - (microtime(true) - $startedAt);

            if ($remaining < self::MinimumEngineSeconds) {
                $errors[$engineName] = "Skipped: {$budget}s live-search deadline reached before this engine started.";

                continue;
            }

            try {
                $engineResults = $search($engine, max(1, (int) floor($remaining)));
                foreach ($engineResults as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowEngine = trim((string) ($row['engine'] ?? '')) ?: $engineName;
                    $displayOnly = $displayOnlyEngine || DisplayOnlySources::isDisplayOnlyEngineName($rowEngine);
                    if ($displayOnlyEngine) {
                        $rowEngine = $engineName;
                    }
                    $results[] = DisplayOnlySources::tagRow($row, $rowEngine, $displayOnly);
                }
            } catch (\Throwable $e) {
                $errors[$engineName] = $e->getMessage();
            }
        }

        return ['results' => $results, 'errors' => $errors];
    }

    /**
     * Short, cache-safe fingerprint of the enabled engine set and endpoint
     * configuration. Cache keys include it so enabling/disabling an optional
     * engine never serves results fetched by a different engine set. Secrets
     * (API keys) are represented only by presence, never by value.
     */
    private function engineSignature(): string
    {
        $names = [];
        foreach ($this->engines as $engine) {
            $names[] = $engine->getName();
        }
        sort($names);

        $config = implode('|', [
            'searxng' => rtrim((string) config('services.searxng.url', ''), '/'),
            'google_cx' => (string) config('services.google_search.cx', ''),
            'google_key_set' => trim((string) config('services.google_search.key', '')) !== '' ? '1' : '0',
            'brave_key_set' => trim((string) config('services.brave_search.key', '')) !== '' ? '1' : '0',
            'tavily_key_set' => trim((string) config('services.tavily.key', '')) !== '' ? '1' : '0',
        ]);

        return substr(sha1(implode(',', $names).'|'.$config), 0, 16);
    }

    /**
     * Mint a fresh user-bound approval token for a generated report and
     * attach it (never cached) to the returned payload.
     *
     * @param  array<string, mixed>|LiveSearchPayload  $payload
     * @return array<string, mixed> Full payload for view (includes display-only)
     */
    private function attachReportToken(array|LiveSearchPayload $payload, SearchIntent $intent, ?int $userId): array
    {
        // Handle both array and LiveSearchPayload inputs.
        // For tokens, always use the cache-safe array (excludes display-only).
        // But return the full payload for the view (with display-only).
        $payloadArray = $payload instanceof LiveSearchPayload ? $payload->toArray() : $payload;
        $fullPayload = $payload instanceof LiveSearchPayload ? $payload->toLiveArray() : $payloadArray;

        $report = $payloadArray['report'] ?? null;
        if (! is_array($report)) {
            $fullPayload['report_token'] = null;
            $fullPayload['approval'] = null;

            return $fullPayload;
        }

        // Only a report with at least one primary source row can be approved;
        // probe sources are never part of the report's approval sources.
        $usableSources = array_filter(
            (array) ($report['sources'] ?? []),
            fn ($row) => is_array($row) && trim((string) ($row['url'] ?? '')) !== ''
        );
        if ($usableSources === []) {
            if (array_key_exists('report_token', $fullPayload)) {
                unset($fullPayload['report_token']);
            }
            if (array_key_exists('approval', $fullPayload)) {
                unset($fullPayload['approval']);
            }

            return $fullPayload;
        }

        $userId ??= auth()->id();
        $token = $this->reportTokens->issue(
            $intent,
            $report,
            $userId !== null ? (int) $userId : null,
            $payloadArray
        );
        $tokenData = $this->reportTokens->get($token);

        $fullPayload['report_token'] = $token;
        $fullPayload['approval'] = [
            'candidate_airports' => $tokenData['candidate_airports'] ?? [],
            'suggested_airports' => $tokenData['suggested_airports'] ?? [],
            'country_code' => $tokenData['country_code'] ?? null,
            'country_name' => $tokenData['country_name'] ?? null,
            'ttl_minutes' => $this->reportTokens->ttlMinutes(),
        ];

        return $fullPayload;
    }

    /**
     * Payload shape for a question that needs clarification: no engines are
     * called, no report is generated.
     *
     * @return array<string, mixed>
     */
    public function clarificationPayload(SearchIntent $intent): array
    {
        return (new LiveSearchPayload(
            airportCode: (string) ($intent->airports[0]['iata'] ?? ''),
            airportName: (string) ($intent->airports[0]['name'] ?? ''),
            countryCode: $intent->countryCode,
            countryName: $intent->countryName,
            countryMode: $intent->airports === [],
            date: $intent->dateFrom,
            results: [],
            totalFound: 0,
            perEngine: [],
            engineErrors: [],
            filteredOutCount: 0,
            filteredOutReasons: [],
            localEvents: [],
            analysis: [],
            searchedAt: now()->toDateTimeString(),
            intent: $intent->toArray(),
            report: null,
            scopeProbe: null,
            question: $intent->question,
        ))->toArray();
    }

    /**
     * @return array{airport: Airport|null, country: Country|null, countryName: string|null, airportName: string, corePhrase: string, countryAirportCodes: list<string>, metroAirportCodes: list<string>, regionAliases: list<string>}
     */
    private function resolveContext(string $code, bool $countryMode, ?string $countryCode): array
    {
        $airport = $code !== '' ? Airport::where('iata_code', $code)->with('country')->first() : null;

        $country = $countryCode
            ? Country::where('code', strtoupper(trim($countryCode)))->first()
            : ($airport?->country);
        $countryName = $country?->name;
        $airportName = $airport?->name ?? ($countryMode ? (string) $countryName : $code);
        $corePhrase = $code !== '' ? $this->corePhrase($airportName, $code) : (string) $countryName;
        $countryAirportCodes = ($countryMode && $country)
            ? Airport::where('country_id', $country->id)->pluck('iata_code')->all()
            : [];
        $metroAirportCodes = $countryMode ? [] : $this->metroClusters->getOtherCodes($code);
        $regionAliases = $countryMode ? [] : $this->metroClusters->getRegionAliases($code);

        return [
            'airport' => $airport,
            'country' => $country,
            'countryName' => $countryName,
            'airportName' => $airportName,
            'corePhrase' => $corePhrase,
            'countryAirportCodes' => $countryAirportCodes,
            'metroAirportCodes' => $metroAirportCodes,
            'regionAliases' => $regionAliases,
        ];
    }

    /**
     * @return list<SearchEngineInterface>
     */
    private function defaultEngines(): array
    {
        $engines = [new GoogleNewsRssEngine];

        $searxngUrl = rtrim((string) config('services.searxng.url', ''), '/');
        if ($searxngUrl !== '') {
            $engines[] = new SearXngEngine($searxngUrl);
        }

        $googleSearchKey = trim((string) config('services.google_search.key', ''));
        $googleSearchCx = trim((string) config('services.google_search.cx', ''));
        if ($googleSearchKey !== '' && $googleSearchCx !== '') {
            $engines[] = new GoogleProgrammableSearchEngine($googleSearchKey, $googleSearchCx);
        }

        $braveSearchKey = trim((string) config('services.brave_search.key', ''));
        if ($braveSearchKey !== '') {
            $engines[] = new BraveSearchEngine($braveSearchKey);
        }

        $tavilyKey = trim((string) config('services.tavily.key', ''));
        if ($tavilyKey !== '') {
            $engines[] = new TavilySearchEngine($tavilyKey);
        }

        return $engines;
    }

    /**
     * @param  list<string>  $metroAirportCodes
     * @return array<int, array<string, mixed>>
     */
    private function localEvents(string $code, ?string $date, ?Airport $airport, ?Country $country = null, array $metroAirportCodes = [], ?string $dateTo = null): array
    {
        $metroAirportIds = $metroAirportCodes !== []
            ? Airport::whereIn('iata_code', $metroAirportCodes)->pluck('id')->all()
            : [];

        $query = EocEvent::with(['airport', 'airline', 'country'])
            ->where(function ($q) use ($airport, $code, $country, $metroAirportIds, $metroAirportCodes) {
                if ($airport) {
                    $q->orWhere('airport_id', $airport->id);
                    if ($metroAirportIds !== []) {
                        $q->orWhereIn('airport_id', $metroAirportIds);
                    }
                    if ($airport->country_id) {
                        $q->orWhere('country_id', $airport->country_id);
                    }
                    $q->orWhere('affected_airports', 'like', "%\"{$code}\"%");
                    foreach ($metroAirportCodes as $metroCode) {
                        $q->orWhere('affected_airports', 'like', "%\"{$metroCode}\"%");
                    }
                } elseif ($country) {
                    $q->orWhere('country_id', $country->id);
                }
                $q->orWhere('scope', 'global');
            })
            ->orderByDesc('start_date');

        if ($date) {
            $rangeEnd = $dateTo ?: $date;
            if ($rangeEnd < $date) {
                [$date, $rangeEnd] = [$rangeEnd, $date];
            }
            $query->whereRaw('DATE(start_date) <= ?', [$rangeEnd])
                ->where(function ($q) use ($date) {
                    $q->whereNull('end_date')->orWhereRaw('DATE(end_date) >= ?', [$date]);
                });
        }

        // Plain arrays only: cached payloads must survive serialization.
        return $query->limit(10)->get()->map(fn ($e) => [
            'event_type' => $e->event_type,
            'description' => $e->description,
            'start_date' => $e->start_date?->format('Y-m-d'),
            'end_date' => $e->end_date?->format('Y-m-d'),
            'start_label' => $e->start_date?->format('d M Y'),
            'end_label' => $e->end_date?->format('d M Y'),
            'scope' => $e->scope,
            'source_url' => $e->source_url,
            'source_name' => $e->source_name,
            'grade' => $e->grade,
            'is_verified' => (bool) $e->is_verified,
        ])->all();
    }

    /**
     * Short phrase news articles actually use for this airport, e.g.
     * "London Heathrow Airport", "Frankfurt Airport", "Washington Dulles Airport".
     * Full database names like "Frankfurt Main Airport" match nothing in news.
     * Turkish names (İstanbul) are normalized to plain ASCII first.
     */
    private function corePhrase(string $airportName, string $code): string
    {
        $normalized = AirportNameNormalizer::normalize($airportName);
        $generic = ['airport', 'international', 'the', 'de', 'da', 'do', 'del', 'la', 'le', 'von', 'am', 'an', 'and', 'of', 'main'];
        $tokens = array_values(array_filter(
            preg_split('/[^A-Za-z]+/', $normalized) ?: [],
            fn ($t) => $t !== '' && ! in_array(strtolower($t), $generic, true)
        ));

        if ($tokens === []) {
            return "{$code} Airport";
        }

        return implode(' ', array_slice($tokens, 0, 2)).' Airport';
    }

    /**
     * Aggregate filtering reasons from saveable and display-only results.
     * Returns a simple summary of counts by reason category.
     *
     * @param  array<string, int>  $saveableReasons
     * @param  array<string, int>  $displayOnlyReasons
     * @return array<string, int>
     */
    private function aggregateReasons(array $saveableReasons, array $displayOnlyReasons): array
    {
        $allReasons = array_merge($saveableReasons, $displayOnlyReasons);

        return array_map('intval', $allReasons);
    }
}
