<?php

namespace Database\Seeders;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use Illuminate\Database\Seeder;

/**
 * Curated extraordinary-circumstances (EoC) events with public sources.
 * Every event carries a source URL and evidence grade; unverified leads
 * are kept out. Run ReferenceDataSeeder first (codes are resolved here).
 */
class EocEventsSeeder extends Seeder
{
    public function run(): void
    {
        $events = [
            [
                'event_type' => 'airline_strike',
                'description' => 'Ryanair pilots strike in Ireland, Belgium, Netherlands, Germany and Portugal. The Court of Appeal later held these strikes were not extraordinary circumstances (Civil Aviation Authority v Ryanair DAC [2022] EWCA Civ 76).',
                'start_date' => '2018-07-25',
                'end_date' => '2018-07-25',
                'airline' => 'FR',
                'scope' => 'airline',
                'source_url' => 'https://www.independent.co.uk/travel/news-and-advice/ryanair-pilots-strike-2018-passenger-compensation-b2006100.html',
                'source_name' => 'The Independent',
                'grade' => 'reputable_reporting',
            ],
            [
                'event_type' => 'airline_strike',
                'description' => 'Air France flight crew and ground staff strike days during spring 2018, including 3, 7, 10, 11, 17, 18, 23 and 24 April.',
                'start_date' => '2018-04-03',
                'end_date' => '2018-04-24',
                'airline' => 'AF',
                'scope' => 'airline',
                'source_url' => 'https://www.rfi.fr/en/france/20180403-air-france-adds-new-strike-dates',
                'source_name' => 'RFI',
                'grade' => 'reputable_reporting',
            ],
            [
                'event_type' => 'airline_strike',
                'description' => 'Lufthansa ground staff strike called by ver.di, affecting flights at Frankfurt and Munich.',
                'start_date' => '2024-03-07',
                'end_date' => '2024-03-08',
                'airline' => 'LH',
                'scope' => 'airline',
                'affected_airports' => ['FRA', 'MUC'],
                'source_url' => 'https://traveltomorrow.com/200000-lufthansa-flyers-to-be-affected-by-another-ground-staff-strike-on-7-and-8-march/',
                'source_name' => 'Travel Tomorrow',
                'grade' => 'reputable_reporting',
            ],
            [
                'event_type' => 'atc_strike',
                'description' => 'French air traffic controllers strike called by SNCTA for 15 September 2023.',
                'start_date' => '2023-09-15',
                'end_date' => '2023-09-15',
                'country' => 'FR',
                'scope' => 'country',
                'source_url' => 'https://www.reuters.com/business/aerospace-defense/french-air-traffic-controllers-union-calls-strike-sept-15-2023-08-29/',
                'source_name' => 'Reuters',
                'grade' => 'reputable_reporting',
            ],
            [
                'event_type' => 'airport_closure',
                'description' => 'Gatwick Airport closed for three days following drone sightings over the airfield; hundreds of flights cancelled.',
                'start_date' => '2018-12-19',
                'end_date' => '2018-12-21',
                'airport' => 'LGW',
                'country' => 'GB',
                'scope' => 'airport',
                'source_url' => 'https://en.wikipedia.org/wiki/Gatwick_Airport_drone_incident',
                'source_name' => 'Wikipedia (Gatwick Airport drone incident)',
                'grade' => 'reputable_reporting',
            ],
            [
                'event_type' => 'volcanic_ash_airspace_closure',
                'description' => 'Eyjafjallajokull eruption ash cloud led to closure of most European airspace from 14 April 2010 (main closure period).',
                'start_date' => '2010-04-14',
                'end_date' => '2010-04-23',
                'country' => 'IS',
                'scope' => 'country',
                'source_url' => 'https://www.eurocontrol.int/sites/default/files/article/attachments/201004-ash-impact-on-traffic.pdf',
                'source_name' => 'Eurocontrol',
                'grade' => 'official_record',
            ],
        ];

        foreach ($events as $event) {
            $airlineCode = $event['airline'] ?? null;
            $airportCode = $event['airport'] ?? null;
            $countryCode = $event['country'] ?? null;

            $airline = $airlineCode ? Airline::where('iata_code', $airlineCode)->first() : null;
            $airport = $airportCode ? Airport::where('iata_code', $airportCode)->first() : null;
            $country = $countryCode ? Country::where('code', $countryCode)->first() : null;

            EocEvent::firstOrCreate(
                [
                    'event_type' => $event['event_type'],
                    'start_date' => $event['start_date'],
                    'airline_id' => $airline?->id,
                    'airport_id' => $airport?->id,
                    'country_id' => $country?->id,
                ],
                [
                    'description' => $event['description'],
                    'end_date' => $event['end_date'],
                    'scope' => $event['scope'],
                    'affected_airports' => $event['affected_airports'] ?? null,
                    'source_url' => $event['source_url'],
                    'source_name' => $event['source_name'],
                    'grade' => $event['grade'],
                    'is_verified' => true,
                ]
            );
        }

        // User-supplied verified events (converted from their EoC workbook
        // by scripts/convert_user_eoc_workbook.py), if present.
        $userCsv = database_path('seeders/data/eoc_events_user.csv');
        if (file_exists($userCsv)) {
            $result = (new \App\Services\EoC\EocCsvImportService())->import(file_get_contents($userCsv));
            if ($this->command) {
                $this->command->info("User EoC CSV: {$result['imported']} imported, ".($result['updated'] ?? 0)." updated, {$result['skipped']} skipped, ".count($result['errors']).' errors.');
            }
        }

        if ($this->command) {
            $this->command->info('EoC events seeded: '.EocEvent::count().' total.');
        }
    }
}
