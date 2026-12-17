<?php

namespace App\Services\Search;

use App\Models\TrustedDomain;
use Illuminate\Support\Facades\Cache;

/**
 * Deep module for source reputation: domain normalization, official /
 * reputable / local lists, and domains learned into trusted_domains.
 * Wikipedia domains are always excluded (product decision).
 *
 * Trust is exact-domain based only: a domain is Official when it is a
 * government suffix or matches the curated official/airline lists, and
 * Reputable/Local when it matches those lists or a learned domain.
 * Matching is by registrable suffix (news.bbc.co.uk matches bbc.co.uk),
 * never by substring, so lookalike domains (evilreuters.com,
 * fakeairportblog.com) do not inherit trust.
 */
class SourceTierEvaluator
{
    /**
     * @return array{0: int, 1: string}|null [tier, label]
     *
     * The $distinctive parameter is retained for call-site compatibility
     * and is intentionally unused: airport-name tokens must never confer
     * Official status on a domain.
     */
    public function evaluate(string $domain, array $distinctive = []): ?array
    {
        $d = $this->normalize($domain);
        if ($d === '' || $d === 'wikipedia.org' || str_ends_with($d, '.wikipedia.org')) {
            return null;
        }

        // Platform / aggregator / CDN hosts (search engines, portals, social
        // networks, helpdesk CDNs) never confer trust, even when an old
        // trusted_domains row exists for them. Their links still display.
        if (PlatformDomainGuard::blocks($d)) {
            return null;
        }

        if (str_ends_with($d, '.gov') || str_ends_with($d, '.gov.uk') || str_ends_with($d, '.gouv.fr')
            || str_ends_with($d, '.europa.eu')) {
            return [1, 'Official'];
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
            'lufthansa.com', 'lufthansagroup.com',
        ];
        if ($this->matchesAny($d, [...$officialExact, ...$airlineOfficial])) {
            return [1, 'Official'];
        }

        // Domains learned from verified imports / human-confirmed saves.
        // Learned tiers win over the built-in reputable/local lists.
        $learned = Cache::remember('trusted-domains-map', 600, fn () => TrustedDomain::pluck('tier', 'domain')->all());
        $learnedTier = $this->matchMap($d, $learned);
        if ($learnedTier !== null) {
            $ranks = ['Official' => 1, 'Reputable' => 2, 'Local news' => 3];
            if (isset($ranks[$learnedTier])) {
                return [$ranks[$learnedTier], $learnedTier];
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
        if ($this->matchesAny($d, $reputable)) {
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
        if ($this->matchesAny($d, $local)) {
            return [3, 'Local news'];
        }

        return null;
    }

    public function isTrusted(string $domain, array $distinctive = []): bool
    {
        return $this->evaluate($domain, $distinctive) !== null;
    }

    private function normalize(string $domain): string
    {
        $d = strtolower(trim($domain));
        $d = preg_replace('/^www\./', '', $d) ?? $d;

        return rtrim($d, '.');
    }

    /**
     * Registrable-suffix match: true when the domain equals a listed
     * domain or is a subdomain of one. Longest match wins because the
     * full domain is checked before stripping leading labels.
     *
     * @param  list<string>  $listed
     */
    private function matchesAny(string $domain, array $listed): bool
    {
        return $this->matchMap($domain, array_fill_keys($listed, true)) !== null;
    }

    /**
     * @param  array<string, mixed>  $map
     */
    private function matchMap(string $domain, array $map): mixed
    {
        $candidate = $domain;
        while ($candidate !== '') {
            if (array_key_exists($candidate, $map)) {
                return $map[$candidate];
            }
            $dot = strpos($candidate, '.');
            if ($dot === false) {
                return null;
            }
            $candidate = substr($candidate, $dot + 1);
        }

        return null;
    }
}
