<?php

namespace App\Services\Search\Engines;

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
     * @return array<int, array{title: string, url: string, source: string, domain: string, snippet: string, date: string|null, engine: string}>
     */
    public function search(
        string $corePhrase,
        string $code,
        ?string $date,
        ?string $countryName,
        bool $countryMode
    ): array {
        $suffix = $date
            ? " after:{$date} before:".Carbon::parse($date)->addDays(2)->toDateString()
            : '';

        if ($countryMode) {
            $queries = [
                "{$countryName} airports strike{$suffix}",
                "{$countryName} air traffic control strike{$suffix}",
                "{$countryName} flights cancelled disruption{$suffix}",
                "{$countryName} airport closed storm{$suffix}",
            ];
        } else {
            $queries = [
                "{$corePhrase} ground stop{$suffix}",
                "{$corePhrase} strike{$suffix}",
                "{$code} ground stop storm{$suffix}",
                "{$corePhrase} disruption cancelled flights{$suffix}",
                "{$corePhrase} weather closure{$suffix}",
            ];
        }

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
                    'q' => $query,
                    'hl' => 'en-GB',
                    'gl' => 'GB',
                    'ceid' => 'GB:en',
                ]);
        }

        foreach ($promises as $promise) {
            try {
                $response = $promise->wait();
                $response->throw();
                $results = array_merge($results, $this->parseGoogleRss($response->body()));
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
