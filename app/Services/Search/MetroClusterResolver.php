<?php

namespace App\Services\Search;

/**
 * Resolves multi-airport metro clusters (e.g. Istanbul IST+SAW, London
 * LHR+LGW+STN+LTN) so a search for one airport also credits evidence that
 * names a sibling airport in the same metro area.
 */
class MetroClusterResolver
{
    /**
     * @var array<string, list<string>>
     */
    private const Clusters = [
        'IST' => ['IST', 'SAW'],
        'SAW' => ['IST', 'SAW'],
        'LHR' => ['LHR', 'LGW', 'STN', 'LTN'],
        'LGW' => ['LHR', 'LGW', 'STN', 'LTN'],
        'STN' => ['LHR', 'LGW', 'STN', 'LTN'],
        'LTN' => ['LHR', 'LGW', 'STN', 'LTN'],
        'CDG' => ['CDG', 'ORY'],
        'ORY' => ['CDG', 'ORY'],
        'JFK' => ['JFK', 'EWR', 'LGA'],
        'EWR' => ['JFK', 'EWR', 'LGA'],
        'LGA' => ['JFK', 'EWR', 'LGA'],
        'LAX' => ['LAX', 'BUR', 'LGB'],
        'BUR' => ['LAX', 'BUR', 'LGB'],
        'LGB' => ['LAX', 'BUR', 'LGB'],
        'ORD' => ['ORD', 'MDW'],
        'MDW' => ['ORD', 'MDW'],
        'IAD' => ['IAD', 'DCA', 'BWI'],
        'DCA' => ['IAD', 'DCA', 'BWI'],
        'BWI' => ['IAD', 'DCA', 'BWI'],
        'SFO' => ['SFO', 'OAK', 'SJC'],
        'OAK' => ['SFO', 'OAK', 'SJC'],
        'SJC' => ['SFO', 'OAK', 'SJC'],
        'HND' => ['HND', 'NRT'],
        'NRT' => ['HND', 'NRT'],
        'GRU' => ['GRU', 'CGH'],
        'CGH' => ['GRU', 'CGH'],
        'EZE' => ['EZE', 'AEP'],
        'AEP' => ['EZE', 'AEP'],
        'FCO' => ['FCO', 'CIA'],
        'CIA' => ['FCO', 'CIA'],
        'MXP' => ['MXP', 'LIN', 'BGY'],
        'LIN' => ['MXP', 'LIN', 'BGY'],
        'BGY' => ['MXP', 'LIN', 'BGY'],
        'TYO' => ['HND', 'NRT'],
        'NYC' => ['JFK', 'EWR', 'LGA'],
        'LON' => ['LHR', 'LGW', 'STN', 'LTN'],
        'PAR' => ['CDG', 'ORY'],
        'MIL' => ['MXP', 'LIN', 'BGY'],
        'ROM' => ['FCO', 'CIA'],
        'CHI' => ['ORD', 'MDW'],
        'WAS' => ['IAD', 'DCA', 'BWI'],
        'SAA' => ['GRU', 'CGH'],
        'BUE' => ['EZE', 'AEP'],
    ];

    /**
     * Regional names news uses for a metro area instead of naming a
     * specific airport (e.g. "the DMV" / "Washington DC" for IAD/DCA/BWI).
     *
     * @var array<string, list<string>>
     */
    private const RegionAliases = [
        'IAD' => ['DMV', 'Washington DC'],
        'DCA' => ['DMV', 'Washington DC'],
        'BWI' => ['DMV', 'Washington DC'],
    ];

    /**
     * Codes in the same metro cluster as the given airport, including itself.
     * Unknown airports resolve to just themselves; an empty code resolves empty.
     *
     * @return list<string>
     */
    public function getCluster(string $airportCode): array
    {
        $code = strtoupper(trim($airportCode));

        if ($code === '') {
            return [];
        }

        return self::Clusters[$code] ?? [$code];
    }

    /**
     * Codes in the cluster other than the airport itself.
     *
     * @return list<string>
     */
    public function getOtherCodes(string $airportCode): array
    {
        $code = strtoupper(trim($airportCode));

        return array_values(array_filter(
            $this->getCluster($code),
            fn (string $other) => $other !== $code
        ));
    }

    /**
     * Regional aliases for every airport in the same metro cluster.
     *
     * @return list<string>
     */
    public function getRegionAliases(string $airportCode): array
    {
        $aliases = [];
        foreach ($this->getCluster($airportCode) as $code) {
            $aliases = array_merge($aliases, self::RegionAliases[$code] ?? []);
        }

        return array_values(array_unique($aliases));
    }

    public function isInSameCluster(string $firstCode, string $secondCode): bool
    {
        $first = strtoupper(trim($firstCode));
        $second = strtoupper(trim($secondCode));

        if ($first === '' || $second === '') {
            return false;
        }

        return in_array($second, $this->getCluster($first), true);
    }
}
