<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\CourtDecision;
use Illuminate\Database\Seeder;

/**
 * Landmark EC261/UK261 court decisions with official sources.
 * Only decisions verified against the publisher (EUR-Lex / Judiciary)
 * are seeded; add new rows here with a source URL as they are verified.
 */
class CourtDecisionsSeeder extends Seeder
{
    public function run(): void
    {
        $cases = [
            [
                'case_name' => 'Sturgeon and Others v Condor Flugdienst (C-402/07) and Böck and Lepuschitz v Air France (C-432/07)',
                'citation' => 'Joined Cases C-402/07 and C-432/07, ECLI:EU:C:2009:716',
                'court' => 'Court of Justice of the European Union (Fourth Chamber)',
                'jurisdiction' => 'EC261',
                'decision_date' => '2009-11-19',
                'country' => null,
                'principle' => 'Passengers who reach their final destination three hours or more after the scheduled arrival time may claim compensation on the same terms as cancelled-flight passengers, unless the carrier proves extraordinary circumstances beyond its actual control that could not have been avoided even if all reasonable measures had been taken. A technical problem is not, without more, an extraordinary circumstance unless it stems from events not inherent in the normal exercise of the carrier\'s activity and beyond its actual control.',
                'summary' => 'Joined preliminary references from Germany and Austria on the concepts of delay and cancellation under Regulation (EC) No 261/2004.',
                'source_url' => 'https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62007CJ0402',
                'source_name' => 'EUR-Lex (CJEU)',
                'document_url' => 'https://eur-lex.europa.eu/legal-content/EN/TXT/PDF/?uri=CELEX:62007CJ0402',
            ],
            [
                'case_name' => 'The Civil Aviation Authority v Ryanair DAC',
                'citation' => '[2022] EWCA Civ 76',
                'court' => 'England and Wales Court of Appeal (Civil Division)',
                'jurisdiction' => 'UK261',
                'decision_date' => '2022-02-02',
                'country' => 'GB',
                'principle' => 'Strikes by the operating carrier\'s own pilots are not "extraordinary circumstances" under Regulation (EC) No 261/2004 (retained EU law); passengers on flights cancelled because of the 2018 pilots\' strikes are entitled to compensation.',
                'summary' => 'The Court of Appeal upheld the CAA\'s interpretation and rejected Ryanair\'s extraordinary-circumstances defence for flights cancelled during the 2018 pilots\' strikes.',
                'source_url' => 'https://www.judiciary.uk/judgments/the-civil-aviation-authority-v-ryanair/',
                'source_name' => 'Courts and Tribunals Judiciary',
            ],
            [
                'case_name' => 'Corina van der Lans v Koninklijke Luchtvaart Maatschappij NV (KLM)',
                'citation' => 'Case C-257/14',
                'court' => 'Court of Justice of the European Union (Ninth Chamber)',
                'jurisdiction' => 'EC261',
                'decision_date' => '2015-09-17',
                'country' => 'NL',
                'principle' => 'An unexpected technical problem — even one not attributable to poor maintenance and not detected during routine maintenance checks — is not an extraordinary circumstance under Article 5(3): such breakdowns are inherent in the normal exercise of a carrier\'s activity, and preventing or repairing them (including replacing a prematurely defective component) is not beyond the carrier\'s actual control (paras 41-44, 49).',
                'summary' => 'Preliminary reference from Rechtbank Amsterdam. The Court also held that Regulation 261/2004 can apply to a passenger departing from a third-country airport to a Member State airport unless equivalent benefits in the third country are evidenced (paras 26-28).',
                'source_url' => 'https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62014CJ0257',
                'source_name' => 'EUR-Lex (CJEU)',
                'document_url' => 'https://eur-lex.europa.eu/legal-content/EN/TXT/PDF/?uri=CELEX:62014CJ0257',
            ],
        ];

        foreach ($cases as $case) {
            $countryCode = $case['country'];
            $country = $countryCode ? Country::where('code', $countryCode)->first() : null;

            CourtDecision::updateOrCreate(
                ['case_name' => $case['case_name']],
                [
                    'citation' => $case['citation'],
                    'court' => $case['court'],
                    'jurisdiction' => $case['jurisdiction'],
                    'decision_date' => $case['decision_date'],
                    'country_id' => $country?->id,
                    'principle' => $case['principle'],
                    'summary' => $case['summary'],
                    'source_url' => $case['source_url'],
                    'source_name' => $case['source_name'],
                    'document_url' => $case['document_url'] ?? null,
                    'is_verified' => true,
                ]
            );
        }

        if ($this->command) {
            $this->command->info('Court decisions seeded: '.CourtDecision::count().' total.');
        }
    }
}
