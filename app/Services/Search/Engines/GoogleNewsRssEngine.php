<?php

namespace App\Services\Search\Engines;

use App\Services\Search\SearchQueryPlan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Google News RSS adapter (always active, key-less).
 *
 * Plain words only: Google News RSS ignores/misparses quoted phrases and OR
 * groups together with after:/before: operators.
 */
class GoogleNewsRssEngine implements SearchEngineInterface
{
    public function getName(): string
    {
        return 'Google News';
    }

    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string, scopeProbe?: bool}>
     */
    public function search(
        string $corePhrase,
        string $code,
        ?string $date,
        ?string $countryName,
        bool $countryMode,
        ?SearchQueryPlan $plan = null
    ): array {
        if ($plan !== null) {
            return $this->plannedSearch($corePhrase, $code, $countryName, $countryMode, $plan);
        }

        $suffix = $date
            ? " after:{$date} before:".Carbon::parse($date)->addDays(2)->toDateString()
            : '';

        if ($countryMode) {
            $queries = [
                ['query' => "{$countryName} airports strike{$suffix}", 'probe' => false],
                ['query' => "{$countryName} air traffic control strike{$suffix}", 'probe' => false],
                ['query' => "{$countryName} flights cancelled disruption{$suffix}", 'probe' => false],
                ['query' => "{$countryName} airport closed storm{$suffix}", 'probe' => false],
            ];
        } else {
            $queries = [
                ['query' => "{$corePhrase} ground stop{$suffix}", 'probe' => false],
                ['query' => "{$corePhrase} strike{$suffix}", 'probe' => false],
                ['query' => "{$code} ground stop storm{$suffix}", 'probe' => false],
                ['query' => "{$corePhrase} disruption cancelled flights{$suffix}", 'probe' => false],
                ['query' => "{$corePhrase} weather closure{$suffix}", 'probe' => false],
            ];
        }

        return $this->runQueries($queries);
    }

    /**
     * Natural-question queries: event terms, the asked date/range, and —
     * only when the question asks about other airports — two concurrent
     * country-scope probe queries tagged with scopeProbe so they are never
     * treated as primary evidence.
     *
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string, scopeProbe?: bool}>
     */
    private function plannedSearch(
        string $corePhrase,
        string $code,
        ?string $countryName,
        bool $countryMode,
        SearchQueryPlan $plan
    ): array {
        $suffix = $plan->dateSuffix();
        $termsPhrase = trim(implode(' ', $plan->terms));
        $queries = [];

        if ($countryMode) {
            $country = (string) $countryName;
            if ($termsPhrase !== '') {
                $queries[] = ['query' => "{$country} airports {$termsPhrase}{$suffix}", 'probe' => false];
                $queries[] = ['query' => "{$country} {$termsPhrase} flights{$suffix}", 'probe' => false];
                $queries[] = ['query' => "{$country} airports disruption closure{$suffix}", 'probe' => false];
            } else {
                $queries[] = ['query' => "{$country} airports strike{$suffix}", 'probe' => false];
                $queries[] = ['query' => "{$country} air traffic control strike{$suffix}", 'probe' => false];
                $queries[] = ['query' => "{$country} flights cancelled disruption{$suffix}", 'probe' => false];
                $queries[] = ['query' => "{$country} airport closed storm{$suffix}", 'probe' => false];
            }

            return $this->runQueries($queries);
        }

        if ($termsPhrase !== '') {
            $queries[] = ['query' => "{$corePhrase} {$termsPhrase}{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$code} airport {$termsPhrase}{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$corePhrase} {$termsPhrase} flights cancelled{$suffix}", 'probe' => false];
        } else {
            $queries[] = ['query' => "{$corePhrase} ground stop{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$corePhrase} strike{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$code} ground stop storm{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$corePhrase} disruption cancelled flights{$suffix}", 'probe' => false];
            $queries[] = ['query' => "{$corePhrase} weather closure{$suffix}", 'probe' => false];
        }

        if ($plan->hasProbe()) {
            $probe = (string) $plan->probeCountryName;
            $probeTerms = $termsPhrase !== '' ? $termsPhrase : 'strike disruption';
            $queries[] = ['query' => "{$probe} airports {$probeTerms}{$suffix}", 'probe' => true];
            $queries[] = ['query' => "{$probe} airports nationwide disruption closure{$suffix}", 'probe' => true];
        }

        return $this->runQueries($queries);
    }

    /**
     * @param  list<array{query: string, probe: bool}>  $queries
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string, scopeProbe?: bool}>
     */
    private function runQueries(array $queries): array
    {
        $results = [];
        $lastError = null;

        // Fire all queries concurrently: wall-clock is bounded by the
        // slowest single request (6s timeout) instead of the sum of
        // 4-5 sequential requests. Results are merged in query order.
        $promises = [];
        foreach ($queries as $index => $query) {
            $promises[$index] = Http::timeout(6)->connectTimeout(3)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'Accept-Language' => 'en-GB,en;q=0.9'])
                ->async()
                ->get('https://news.google.com/rss/search', [
                    'q' => $query['query'],
                    'hl' => 'en-GB',
                    'gl' => 'GB',
                    'ceid' => 'GB:en',
                ]);
        }

        foreach ($promises as $index => $promise) {
            $isProbe = $queries[$index]['probe'] ?? false;
            try {
                $response = $promise->wait();
                $response->throw();
                $parsed = $this->parseGoogleRss($response->body());
                if ($isProbe) {
                    foreach ($parsed as &$item) {
                        $item['scopeProbe'] = true;
                    }
                    unset($item);
                }
                $results = array_merge($results, $parsed);
                $lastError = null;
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        if ($results === [] && $lastError !== null) {
            throw $lastError;
        }

        return $results;
    }

    /**
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string}>
     */
    private function parseGoogleRss(string $body): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new \RuntimeException('Unexpected Google News response');
        }

        if (! isset($xml->channel->item)) {
            return [];
        }

        $results = [];
        foreach ($xml->channel->item as $item) {
            $sourceUrl = isset($item->source) ? trim((string) ($item->source['url'] ?? '')) : '';
            $results[] = [
                'title' => trim((string) $item->title),
                'url' => trim((string) $item->link),
                'source' => isset($item->source) ? trim((string) $item->source) : 'Google News',
                'domain' => $sourceUrl !== '' ? (parse_url($sourceUrl, PHP_URL_HOST) ?: '') : '',
                'snippet' => trim(strip_tags((string) ($item->description ?? ''))),
                'date' => isset($item->pubDate) ? Carbon::parse((string) $item->pubDate)->toDateString() : null,
                'engine' => 'Google News',
            ];
        }

        return $results;
    }
}
