<?php

namespace Database\Seeders;

use App\Models\CourtSource;
use Illuminate\Database\Seeder;

/**
 * European court websites whose decisions regularly decide air-passenger
 * rights (EC 261/2004 in the EU/EEA, UK261 in the UK) cases.
 *
 * Domains were checked live (HTTP response) on 2026-12-16; portals that did
 * not resolve from the seeding environment (Greece, Latvia, Slovakia,
 * Sweden's hogstdomstolen.se, Denmark's hoejesteret.dk, Poland's
 * orzeczenia.sn.pl subdomain) were deliberately left out rather than guessed.
 *
 * Idempotent: updateOrCreate keyed by domain, safe to re-run.
 */
class CourtSourcesSeeder extends Seeder
{
    public function run(): void
    {
        $sources = [
            // EU institutions
            ['eur-lex.europa.eu', 'EU Court of Justice (EUR-Lex)', 'EC261', 'CJEU judgments incl. landmark EC261 rulings'],
            ['curia.europa.eu', 'Court of Justice of the EU (Curia)', 'EC261', 'CJEU judgments portal'],

            // UK & Ireland
            ['judiciary.uk', 'UK Judiciary', 'Both', 'England & Wales judgments (UK261 + retained EC261 era)'],
            ['supremecourt.uk', 'UK Supreme Court', 'UK261', 'UK Supreme Court judgments'],
            ['bailii.org', 'BAILII (UK & Ireland)', 'Both', 'British & Irish Legal Information Institute case law'],
            ['courts.ie', 'Courts Service of Ireland', 'EC261', 'Irish court judgments'],

            // Spain
            ['poderjudicial.es', 'Poder Judicial (Spain)', 'EC261', 'Tribunal Supremo, Audiencias Provinciales and consumer courts (airline claims)'],

            // France
            ['courdecassation.fr', 'Cour de cassation (France)', 'EC261', 'French supreme court decisions'],
            ['legifrance.gouv.fr', 'Légifrance Jurisprudence (France)', 'EC261', 'French jurisprudence database'],

            // Germany
            ['bundesgerichtshof.de', 'Bundesgerichtshof (Germany)', 'EC261', 'Federal Court of Justice — many EC261 airline cases'],
            ['dejure.org', 'dejure.org Case Law (Germany)', 'EC261', 'German case law database'],

            // Netherlands
            ['rechtspraak.nl', 'Rechtspraak (Netherlands)', 'EC261', 'Dutch judiciary open judgments (incl. KLM cases)'],

            // Italy
            ['cortedicassazione.it', 'Corte di Cassazione (Italy)', 'EC261', 'Italian Court of Cassation'],

            // Austria
            ['ris.bka.gv.at', 'RIS Case Law (Austria)', 'EC261', 'Rechtsinformationssystem — Austrian courts incl. OGH'],

            // Portugal
            ['dgsi.pt', 'DGSI Jurisprudência (Portugal)', 'EC261', 'Portuguese jurisprudence database (consumer/aviation claims)'],

            // Belgium
            ['juridat.be', 'Hof van Cassatie (Belgium)', 'EC261', 'Belgian Court of Cassation judgments'],

            // Poland
            ['sn.pl', 'Sąd Najwyższy (Poland)', 'EC261', 'Polish Supreme Court judgments'],

            // Czechia
            ['nsoud.cz', 'Nejvyšší soud (Czechia)', 'EC261', 'Czech Supreme Court decisions'],

            // Norway (EEA — EC261 applies)
            ['lovdata.no', 'Lovdata (Norway)', 'EC261', 'Norwegian judgments database'],
            ['domstol.no', 'Domstolene (Norway)', 'EC261', 'Norwegian courts portal'],

            // Sweden
            ['domstol.se', 'Sveriges Domstolar (Sweden)', 'EC261', 'Swedish courts / Högsta domstolen'],

            // Denmark
            ['domstol.dk', 'Danmarks Domstole (Denmark)', 'EC261', 'Danish courts portal'],

            // Finland
            ['finlex.fi', 'Finlex (Finland)', 'EC261', 'Finnish law and KKO precedents'],

            // Hungary
            ['kuria-birosag.hu', 'Kúria (Hungary)', 'EC261', 'Hungarian Supreme Court (Kúria)'],

            // Romania
            ['iccj.ro', 'Înalta Curte de Casație și Justiție (Romania)', 'EC261', 'Romanian High Court of Cassation'],

            // Croatia
            ['vsrh.hr', 'Vrhovni sud (Croatia)', 'EC261', 'Croatian Supreme Court'],

            // Slovenia
            ['sodisce.si', 'Vrhovno sodišče (Slovenia)', 'EC261', 'Slovenian Supreme Court'],

            // Estonia
            ['riigikohus.ee', 'Riigikohus (Estonia)', 'EC261', 'Estonian Supreme Court'],

            // Lithuania
            ['lat.lt', 'Lietuvos Aukščiausiasis Teismas (Lithuania)', 'EC261', 'Lithuanian Supreme Court'],

            // Malta
            ['justiceservices.gov.mt', 'Courts of Malta (Justice Services)', 'EC261', 'Maltese court judgments'],
        ];

        foreach ($sources as [$domain, $courtName, $jurisdiction, $notes]) {
            CourtSource::updateOrCreate(
                ['domain' => $domain],
                [
                    'court_name' => $courtName,
                    'jurisdiction' => $jurisdiction,
                    'is_active' => true,
                    'notes' => 'Seeded 2026-12-16 — '.$notes,
                ]
            );
        }
    }
}
