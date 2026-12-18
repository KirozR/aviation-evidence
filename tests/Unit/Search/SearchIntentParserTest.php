<?php

namespace Tests\Unit\Search;

use App\Models\Airport;
use App\Models\Country;
use App\Services\Search\SearchIntentParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchIntentParserTest extends TestCase
{
    use RefreshDatabase;

    private SearchIntentParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new SearchIntentParser;

        $nl = Country::create(['name' => 'Netherlands', 'code' => 'NL']);
        $gb = Country::create(['name' => 'United Kingdom', 'code' => 'GB']);
        $cn = Country::create(['name' => 'China', 'code' => 'CN']);

        Airport::create(['iata_code' => 'AMS', 'name' => 'Amsterdam Airport Schiphol', 'city' => 'Amsterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'RTM', 'name' => 'Rotterdam The Hague Airport', 'city' => 'Rotterdam', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'EIN', 'name' => 'Eindhoven Airport', 'city' => 'Eindhoven', 'country_id' => $nl->id]);
        Airport::create(['iata_code' => 'LHR', 'name' => 'London Heathrow Airport', 'city' => 'London', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'LGW', 'name' => 'London Gatwick Airport', 'city' => 'London', 'country_id' => $gb->id]);
        Airport::create(['iata_code' => 'CAN', 'name' => 'Guangzhou Baiyun International Airport', 'city' => 'Guangzhou', 'country_id' => $cn->id]);
    }

    public function test_parses_ams_strike_question(): void
    {
        $intent = $this->parser->parse('Did AMS airport have a strike on 5 June 2026?');

        $this->assertSame(['AMS'], array_column($intent->airports, 'iata'));
        $this->assertSame('NL', $intent->countryCode);
        $this->assertSame('2026-06-05', $intent->dateFrom);
        $this->assertSame('2026-06-05', $intent->dateTo);
        $this->assertFalse($intent->dateAmbiguous);
        $this->assertContains('strike', $intent->eventTypes);
        $this->assertNull($intent->scopeQuestion);
        $this->assertSame([], $intent->clarifications);
        $this->assertTrue($intent->canSearch());
    }

    public function test_parses_other_airports_scope_question_and_multiple_event_types(): void
    {
        $intent = $this->parser->parse('Did AMS airport on 5 June 2026 have a strike affecting aviation or ATC, and did it affect any other airport?');

        $this->assertSame(['AMS'], array_column($intent->airports, 'iata'));
        $this->assertSame('other_airports', $intent->scopeQuestion);
        $this->assertContains('strike', $intent->eventTypes);
        $this->assertContains('atc', $intent->eventTypes);
        $this->assertTrue($intent->canSearch());
    }

    public function test_ambiguous_numeric_date_is_flagged_and_confirmation_is_accepted(): void
    {
        $ambiguous = $this->parser->parse('Did AMS have a strike on 05-06-2026?');

        $this->assertTrue($ambiguous->dateAmbiguous);
        $this->assertFalse($ambiguous->canSearch());
        $this->assertNull($ambiguous->dateFrom);
        $this->assertCount(2, $ambiguous->dateOptions);
        $this->assertSame(['2026-06-05', '2026-05-06'], array_column($ambiguous->dateOptions, 'date_from'));
        $this->assertNotEmpty($ambiguous->clarifications);

        $confirmed = $this->parser->parse('Did AMS have a strike on 05-06-2026?', [
            'date_from' => '2026-06-05',
            'date_to' => '2026-06-05',
        ]);

        $this->assertFalse($confirmed->dateAmbiguous);
        $this->assertSame('2026-06-05', $confirmed->dateFrom);
        $this->assertTrue($confirmed->canSearch());
        $this->assertNotEmpty($confirmed->assumptions);
    }

    public function test_ambiguous_numeric_date_confirmation_must_match_an_offered_option(): void
    {
        $intent = $this->parser->parse('Did AMS have a strike on 05-06-2026?', [
            'date_from' => '2026-08-08',
            'date_to' => '2026-08-08',
        ]);

        $this->assertTrue($intent->dateAmbiguous);
        $this->assertFalse($intent->canSearch());
    }

    public function test_single_valid_numeric_reading_is_accepted_with_assumption(): void
    {
        $intent = $this->parser->parse('Did AMS have a strike on 06/25/2026?');

        $this->assertFalse($intent->dateAmbiguous);
        $this->assertSame('2026-06-25', $intent->dateFrom);
        $this->assertTrue($intent->canSearch());
        $this->assertNotEmpty($intent->assumptions);
    }

    public function test_parses_date_range(): void
    {
        $named = $this->parser->parse('Did AMS have a strike from 5 June 2026 to 7 June 2026?');
        $this->assertSame('2026-06-05', $named->dateFrom);
        $this->assertSame('2026-06-07', $named->dateTo);
        $this->assertTrue($named->canSearch());

        $short = $this->parser->parse('Did AMS airport have a strike on 5-7 June 2026?');
        $this->assertSame('2026-06-05', $short->dateFrom);
        $this->assertSame('2026-06-07', $short->dateTo);

        $iso = $this->parser->parse('Did AMS have a strike from 2026-06-05 to 2026-06-07?');
        $this->assertSame('2026-06-05', $iso->dateFrom);
        $this->assertSame('2026-06-07', $iso->dateTo);
    }

    public function test_inverted_date_range_asks_for_clarification(): void
    {
        $intent = $this->parser->parse('Did AMS have a strike from 7 June 2026 to 5 June 2026?');

        $this->assertFalse($intent->canSearch());
        $this->assertNotEmpty($intent->clarifications);
    }

    public function test_parses_country_wide_question_with_scope_wording(): void
    {
        foreach (['Were there nationwide strikes in the Netherlands on 5 June 2026?', 'Were there strikes across the country in the Netherlands on 5 June 2026?'] as $question) {
            $intent = $this->parser->parse($question);

            $this->assertSame([], $intent->airports);
            $this->assertSame('NL', $intent->countryCode);
            $this->assertSame('Netherlands', $intent->countryName);
            $this->assertSame('2026-06-05', $intent->dateFrom);
            $this->assertContains('strike', $intent->eventTypes);
            $this->assertNotNull($intent->scopeQuestion);
            $this->assertTrue($intent->canSearch());
        }
    }

    public function test_ambiguous_city_requires_airport_confirmation(): void
    {
        $intent = $this->parser->parse('Did London airport have a strike on 5 June 2026?');

        $this->assertSame([], $intent->airports);
        $this->assertFalse($intent->canSearch());
        $this->assertNotEmpty($intent->pending['airports']['options'] ?? []);
        $options = array_column($intent->pending['airports']['options'], 'iata');
        $this->assertContains('LHR', $options);
        $this->assertContains('LGW', $options);

        $confirmed = $this->parser->parse('Did London airport have a strike on 5 June 2026?', ['airport' => 'LHR']);
        $this->assertSame(['LHR'], array_column($confirmed->airports, 'iata'));
        $this->assertTrue($confirmed->canSearch());
    }

    public function test_unknown_iata_code_asks_for_clarification_instead_of_guessing(): void
    {
        $intent = $this->parser->parse('Did ZZZ airport have a strike on 5 June 2026?');

        $this->assertSame([], $intent->airports);
        $this->assertFalse($intent->canSearch());
        $this->assertSame('ZZZ', $intent->pending['unknown_code'] ?? null);
        $this->assertStringContainsString('ZZZ', implode(' ', $intent->clarifications));
    }

    public function test_ordinary_words_are_not_treated_as_iata_codes(): void
    {
        $intent = $this->parser->parse('Can there be a strike at AMS on 5 June 2026?');

        $this->assertSame(['AMS'], array_column($intent->airports, 'iata'));

        $noise = $this->parser->parse('For the ATC strike on 5 June 2026, can any airport be affected?');
        $this->assertSame([], $noise->airports);
    }

    public function test_airport_name_distinctive_token_resolves_without_code(): void
    {
        $intent = $this->parser->parse('Did Schiphol have a strike on 5 June 2026?');

        $this->assertSame(['AMS'], array_column($intent->airports, 'iata'));
        $this->assertTrue($intent->canSearch());
    }

    public function test_no_airport_or_country_asks_for_target(): void
    {
        $intent = $this->parser->parse('Were there strikes on 5 June 2026?');

        $this->assertFalse($intent->canSearch());
        $this->assertNotEmpty($intent->clarifications);
    }
}
