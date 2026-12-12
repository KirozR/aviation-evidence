<?php

namespace App\Services\Search;

class ImpactSummaryService
{
    /**
     * Build an impact summary from search results.
     *
     * @param array $results  Array of result items, each with 'airport', 'country', 'source_url', 'grade' (official/reputable/lead)
     * @param string $targetAirport  The airport originally searched
     * @param string $targetCountry  The country of that airport
     * @return array ['scope' => 'nationwide'|'specific'|'unresolved', 'airports' => array, 'sources' => array, 'message' => string]
     */
    public function build(array $results, string $targetAirport, string $targetCountry): array
    {
        $namedAirports = [];
        $sources = [];
        $hasNationwide = false;

        foreach ($results as $r) {
            $airport = $r['airport'] ?? null;
            $country = $r['country'] ?? null;
            $url = $r['source_url'] ?? null;
            $grade = $r['grade'] ?? 'lead';

            if ($url && !in_array($url, array_column($sources, 'url'))) {
                $sources[] = ['url' => $url, 'grade' => $grade];
            }

            if ($country === $targetCountry && empty($airport)) {
                $hasNationwide = true;
            } elseif ($airport && $airport !== $targetAirport) {
                if (!in_array($airport, $namedAirports)) {
                    $namedAirports[] = $airport;
                }
            }
        }

        if ($hasNationwide) {
            return [
                'scope'    => 'nationwide',
                'airports' => $namedAirports,
                'sources'  => $sources,
                'message'  => "Nationwide disruption reported. Supporting sources: " . implode(', ', array_map(fn($s) => $s['url'], $sources)),
            ];
        }

        if (!empty($namedAirports)) {
            return [
                'scope'    => 'specific',
                'airports' => $namedAirports,
                'sources'  => $sources,
                'message'  => "Specific airports named: " . implode(', ', $namedAirports) . ". Wider impact remains unresolved. Supporting sources: " . implode(', ', array_map(fn($s) => $s['url'], $sources)),
            ];
        }

        return [
            'scope'    => 'unresolved',
            'airports' => [],
            'sources'  => $sources,
            'message'  => "Impact unresolved — available headlines establish neither nationwide nor specific-airport scope.",
        ];
    }
}
