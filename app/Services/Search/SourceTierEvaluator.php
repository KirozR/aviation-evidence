<?php

namespace App\Services\Search;

use App\Models\TrustedDomain;
use Illuminate\Support\Facades\Cache;

/**
 * Deep module for source reputation: domain normalization, official /
 * reputable / local lists, and domains learned into trusted_domains.
 * Wikipedia domains are always excluded (product decision).
 */
class SourceTierEvaluator
{
    /**
     * @return array{0: int, 1: string}|null [tier, label]
     */
    public function evaluate(string $domain, array $distinctive = []): ?array
    {
        $d = strtolower(preg_replace('/^www\./', '', trim($domain)) ?? '');
        if ($d === '' || $d === 'wikipedia.org' || str_ends_with($d, '.wikipedia.org')) {
            return null;
        }

        $officialExact = [
            'civilaviationauthority.co.uk', 'caa.co.uk', 'eurocontrol.int',
            'easa.europa.eu', 'eur-lex.europa.eu', 'ec.europa.eu',
            'transport.ec.europa.eu', 'judiciary.uk', 'supremecourt.uk',
            'heathrow.com', 'fraport.com', 'aena.es', 'paris-aeroport.fr',
            'parisaeroports.fr', 'adp.fr', 'schiphol.nl', 'flydulles.com',
        ];
        $airlineOfficial = [
            'ryanair.com', 'airfrance.com', 'klm.com', 'easyjet.com',
            'britishairways.com', 'iberia.com', 'vueling.com', 'finnair.com',
            'flysas.com', 'sasgroup.net', 'swiss.com', 'austrian.com',
            'brusselsairlines.com', 'flytap.com', 'tapportugal.com',
            'aegeanair.com', 'lot.com', 'wizzair.com', 'jet2.com',
            'virginatlantic.com', 'emirates.com', 'qatarairways.com',
            'etihad.com', 'turkishairlines.com',
        ];
        $airportDomain = str_contains($d, 'airport')
            || str_contains($d, 'heathrow')
            || str_starts_with($d, 'fly'.$this->domainToken($distinctive));
        foreach ($distinctive as $token) {
            if (strlen($token) >= 4 && (str_contains($d, $token.'-airport') || $d === $token.'.com')) {
                $airportDomain = true;
                break;
            }
        }
        if (str_ends_with($d, '.gov') || str_ends_with($d, '.gov.uk') || str_ends_with($d, '.gouv.fr')
            || str_ends_with($d, '.europa.eu')
            || in_array($d, $officialExact, true)
            || $airportDomain
            || str_contains($d, 'lufthansa')
            || in_array($d, $airlineOfficial, true)) {
            return [1, 'Official'];
        }

        // Domains learned from verified imports / human-confirmed saves.
        $learned = Cache::remember('trusted-domains-map', 600, fn () => TrustedDomain::pluck('tier', 'domain')->all());
        if (isset($learned[$d])) {
            $ranks = ['Official' => 1, 'Reputable' => 2, 'Local news' => 3];
            if (isset($ranks[$learned[$d]])) {
                return [$ranks[$learned[$d]], $learned[$d]];
            }
        }

        $reputable = [
            'reuters.com', 'apnews.com', 'bbc.com', 'bbc.co.uk', 'dw.com',
            'theguardian.com', 'france24.com', 'euronews.com',
            'independent.co.uk', 'ft.com', 'bloomberg.com', 'skynews.com',
            'itv.com', 'lemonde.fr', 'elpais.com', 'faz.net', 'ansa.it',
            'politico.eu', 'flightglobal.com', 'aerotime.aero',
            'aljazeera.com', 'theweek.com',
            'standard.co.uk', 'irishtimes.com', 'rte.ie', 'welt.de',
            'zeit.de', 'sueddeutsche.de', 'handelsblatt.com', 'spiegel.de',
            'tagesschau.de', 'franceinfo.fr', 'francetvinfo.fr',
            'lefigaro.fr', 'liberation.fr', 'elmundo.es', 'abc.es',
            'repubblica.it', 'corriere.it', 'nos.nl', 'volkskrant.nl',
            'svt.se', 'dn.se', 'yle.fi', 'dr.dk', 'nrk.no',
            'aftenposten.no', 'hs.fi', 'ekathimerini.com',
            'luxtimes.lu', 'rtl.lu', 'today.rtl.lu',
            'nytimes.com', 'wsj.com', 'washingtonpost.com',
            'thetimes.co.uk', 'telegraph.co.uk', 'economist.com', 'pbs.org',
        ];
        if (in_array($d, $reputable, true)) {
            return [2, 'Reputable'];
        }

        $local = [
            'wjla.com', 'fox5dc.com', 'wtop.com', 'nbcwashington.com',
            'baltimoresun.com', 'nj.com', 'latimes.com', 'sfchronicle.com',
            'seattletimes.com', 'dallasnews.com', 'chron.com', 'ajc.com',
            'miamiherald.com', 'startribune.com', 'denverpost.com',
            'azcentral.com', 'bostonglobe.com',
            'manchestereveningnews.co.uk', 'liverpoolecho.co.uk',
            'birminghammail.co.uk', 'chroniclelive.co.uk',
            'dailyrecord.co.uk', 'scotsman.com', 'heraldscotland.com',
            'walesonline.co.uk', 'belfasttelegraph.co.uk',
        ];
        if (in_array($d, $local, true)) {
            return [3, 'Local news'];
        }

        return null;
    }

    public function isTrusted(string $domain, array $distinctive = []): bool
    {
        return $this->evaluate($domain, $distinctive) !== null;
    }

    /**
     * @param  list<string>  $distinctive
     */
    private function domainToken(array $distinctive): string
    {
        foreach ($distinctive as $token) {
            if (strlen($token) >= 4) {
                return $token;
            }
        }

        return '';
    }
}
