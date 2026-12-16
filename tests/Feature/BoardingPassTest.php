<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\User;
use App\Services\Attachments\BcbpParser;
use App\Services\Attachments\BoardingPassExtractor;
use App\Services\Attachments\LocalTesseractOcrService;
use App\Services\Attachments\OcrBoardingPassParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BoardingPassTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Editor',
            'email' => 'bp-editor@example.com',
            'password' => 'password',
            'role' => 'Admin',
            'is_active' => true,
        ]);
    }

    private function makeClaim(): Claim
    {
        $claim = Claim::create([
            'internal_id' => 'CLM-BP-1',
            'jurisdiction' => 'EC261',
            'claim_type' => 'delay',
            'status' => 'open',
        ]);
        ClaimLeg::create([
            'claim_id' => $claim->id,
            'leg_order' => 1,
            'flight_number' => 'XX100',
            'dep_airport' => 'AAA',
            'arr_airport' => 'BBB',
            'dep_date' => '2026-02-17',
        ]);

        return $claim;
    }

    public function test_bcbp_parser_reads_mandatory_fields(): void
    {
        $parser = new BcbpParser;

        $parsed = $parser->parse('M1PADRONGOMEZ/CARLO   EK51KC  MADSPCIB 3842 117N016B0109 14B>5181WM8117BIB              2A0752376813598 2   IB IB00000000           8  ');
        $this->assertSame('PADRONGOMEZ/CARLO', $parsed['passenger_name']);
        $this->assertSame('K51KC', $parsed['booking_ref']);
        $this->assertSame('MAD', $parsed['dep_airport']);
        $this->assertSame('SPC', $parsed['arr_airport']);
        $this->assertSame('IB3842', $parsed['flight_number']);
        $this->assertSame(117, $parsed['flight_date_julian']);
        $this->assertSame('016B', $parsed['seat']);

        $short = $parser->parse('M1PORTASSE/MICHEL     E       AMSCDGKL 1227 044M019A0001 300');
        $this->assertSame('PORTASSE/MICHEL', $short['passenger_name']);
        $this->assertNull($short['booking_ref']);
        $this->assertSame('AMS', $short['dep_airport']);
        $this->assertSame('CDG', $short['arr_airport']);
        $this->assertSame('KL1227', $short['flight_number']);
        $this->assertSame(44, $short['flight_date_julian']);

        $this->assertNull($parser->parse('NOT A BOARDING PASS BARCODE STRING AT ALL'));
    }

    public function test_extraction_merges_vision_fields_and_persists_result(): void
    {
        Storage::fake('local');
        config([
            'services.boarding_pass.provider' => 'nvidia',
            'services.boarding_pass.external_vision_enabled' => true,
            'services.boarding_pass.key' => 'test-key',
            'services.boarding_pass.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.boarding_pass.vision_model' => 'test-vision-model',
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('claims/1/pass.png', $png);

        $claim = $this->makeClaim();
        $attachment = $claim->attachments()->create([
            'user_id' => $this->makeAdmin()->id,
            'file_name' => 'pass.png',
            'file_path' => 'claims/1/pass.png',
            'mime_type' => 'image/png',
            'file_size' => strlen($png),
            'category' => 'evidence',
        ]);

        Http::fake([
            '*integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(['legs' => [
                            [
                                'passenger_name' => 'TESTPASSENGER/ALEX',
                                'flight_number' => 'AI2018',
                                'dep_airport' => 'LHR',
                                'arr_airport' => 'DEL',
                                'dep_date' => '2026-02-17',
                                'dep_date_text' => '17 FEB 2026',
                                'dep_time' => '21:05',
                                'seat' => '38D',
                                'booking_ref' => null,
                                'e_ticket_number' => '1234567890123',
                            ],
                            [
                                'passenger_name' => 'TESTPASSENGER/ALEX',
                                'flight_number' => 'AI1702',
                                'dep_airport' => 'DEL',
                                'arr_airport' => 'VTZ',
                                'dep_date' => '2026-02-18',
                                'dep_date_text' => '18 FEB 2026',
                                'dep_time' => null,
                                'seat' => '31E',
                                'booking_ref' => null,
                                'e_ticket_number' => '1234567890123',
                            ],
                        ]]),
                    ],
                ]],
            ], 200),
        ]);

        $result = app(BoardingPassExtractor::class)->processAttachment($attachment);

        $this->assertNotSame('error', $result['status']);
        $this->assertCount(2, $result['legs']);
        $this->assertSame('AI2018', $result['legs'][0]['flight_number']);
        $this->assertSame('LHR', $result['legs'][0]['dep_airport']);
        $this->assertSame('2026-02-17', $result['legs'][0]['dep_date']);
        $this->assertSame('1234567890123', $result['legs'][0]['e_ticket_number']);
        $this->assertSame('vision', $result['legs'][0]['sources']['e_ticket_number'] ?? null);
        $this->assertSame('AI1702', $result['legs'][1]['flight_number']);
        $this->assertSame('DEL', $result['legs'][1]['dep_airport']);
        $this->assertSame('VTZ', $result['legs'][1]['arr_airport']);

        $attachment->refresh();
        $this->assertNotNull($attachment->boarding_processed_at);
        $this->assertCount(2, $attachment->boarding_extracted_data['legs']);
    }

    public function test_external_vision_is_off_by_default_and_sends_nothing(): void
    {
        Storage::fake('local');
        config([
            'services.boarding_pass.provider' => 'local',
            'services.boarding_pass.external_vision_enabled' => false,
            'services.boarding_pass.key' => 'test-key',
            'services.boarding_pass.base_url' => 'https://integrate.api.nvidia.com/v1',
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('claims/1/pass-local.png', $png);

        $claim = $this->makeClaim();
        $attachment = $claim->attachments()->create([
            'user_id' => $this->makeAdmin()->id,
            'file_name' => 'pass-local.png',
            'file_path' => 'claims/1/pass-local.png',
            'mime_type' => 'image/png',
            'file_size' => strlen($png),
            'category' => 'evidence',
        ]);

        Http::fake();

        $result = app(BoardingPassExtractor::class)->processAttachment($attachment);

        $this->assertCount(0, $result['legs']);
        $this->assertStringContainsString('External vision disabled', (string) $result['error']);

        $attachment->refresh();
        $this->assertStringContainsString('External vision disabled', (string) $attachment->boarding_error);

        Http::assertNothingSent();
    }

    public function test_ocr_fallback_fields_are_marked_needs_review_when_vision_is_off(): void
    {
        Storage::fake('local');
        config([
            'services.boarding_pass.provider' => 'local',
            'services.boarding_pass.external_vision_enabled' => false,
            'services.boarding_pass.key' => 'test-key',
        ]);

        $fakeOcr = new class extends LocalTesseractOcrService
        {
            public function extractText(string $imagePath): array
            {
                return [
                    'status' => 'completed',
                    'text' => 'Passenger: Alex Example Flight: BA2490 From: LHR To: FCO Date: 17 Feb 2026 Seat: 12A Booking ref: XK7P2Q',
                    'error' => null,
                    'model' => 'local-tesseract',
                ];
            }
        };
        app()->instance(LocalTesseractOcrService::class, $fakeOcr);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('claims/1/pass-ocr.png', $png);

        $claim = $this->makeClaim();
        $attachment = $claim->attachments()->create([
            'user_id' => $this->makeAdmin()->id,
            'file_name' => 'pass-ocr.png',
            'file_path' => 'claims/1/pass-ocr.png',
            'mime_type' => 'image/png',
            'file_size' => strlen($png),
            'category' => 'evidence',
        ]);

        Http::fake();

        $result = app(BoardingPassExtractor::class)->processAttachment($attachment);

        $this->assertCount(1, $result['legs']);
        $this->assertSame('BA2490', $result['legs'][0]['flight_number']);
        $this->assertSame('2026-02-17', $result['legs'][0]['dep_date']);
        $this->assertSame('ocr', $result['legs'][0]['sources']['flight_number']);
        $this->assertTrue($result['legs'][0]['needs_review']);

        Http::assertNothingSent();
    }

    public function test_barcode_values_win_over_ocr_in_merge(): void
    {
        $claim = $this->makeClaim();
        $attachment = $claim->attachments()->create([
            'user_id' => $this->makeAdmin()->id,
            'file_name' => 'pass-merge.png',
            'file_path' => 'claims/1/pass-merge.png',
            'mime_type' => 'image/png',
            'file_size' => 100,
            'category' => 'evidence',
        ]);

        $barcode = [
            'passenger_name' => 'BARCODE/PAX',
            'booking_ref' => 'ABC123',
            'e_ticket_number' => null,
            'flight_number' => 'BA2490',
            'dep_airport' => 'LHR',
            'arr_airport' => 'FCO',
            'dep_date' => '2026-02-17',
            'dep_date_text' => null,
            'dep_time' => null,
            'seat' => null,
        ];

        $ocr = app(OcrBoardingPassParser::class)
            ->parse('Passenger: Ocr Person Flight: XX999 From: AAA To: BBB Date: 18 Feb 2026 Seat: 7C');

        $extractor = app(BoardingPassExtractor::class);
        $method = new \ReflectionMethod($extractor, 'mergeLegs');
        $method->setAccessible(true);
        $merged = $method->invoke($extractor, [$barcode], [], $attachment, [$ocr]);

        $this->assertCount(1, $merged);
        $this->assertSame('BA2490', $merged[0]['flight_number']);
        $this->assertSame('barcode', $merged[0]['sources']['flight_number']);
        $this->assertSame('BARCODE/PAX', $merged[0]['passenger_name']);
        $this->assertSame('7C', $merged[0]['seat']);
        $this->assertSame('ocr', $merged[0]['sources']['seat']);
        $this->assertTrue($merged[0]['needs_review']);
    }

    public function test_apply_boarding_pass_updates_claim_and_clears_stale_assessment(): void
    {
        $claim = $this->makeClaim();
        $claim->update([
            'eoc_status' => 'eoc_confirmed',
            'eoc_recommendation' => 'Recommend Closure',
            'ai_triage' => ['category' => 'weather'],
        ]);
        $claim->legs()->first()->update([
            'eoc_status' => 'eoc_confirmed',
            'eoc_message' => 'Stale',
        ]);

        $admin = $this->makeAdmin();
        $attachment = $claim->attachments()->create([
            'user_id' => $admin->id,
            'file_name' => 'pass.png',
            'file_path' => 'claims/1/pass.png',
            'mime_type' => 'image/png',
            'file_size' => 100,
            'category' => 'evidence',
            'boarding_extracted_data' => [
                'legs' => [[
                    'passenger_name' => 'TESTPASSENGER/ALEX',
                    'booking_ref' => 'ABC123',
                    'e_ticket_number' => '1234567890123',
                    'flight_number' => 'BA2490',
                    'dep_airport' => 'LHR',
                    'arr_airport' => 'FCO',
                    'dep_date' => '2026-12-10',
                    'dep_time' => '09:15',
                    'seat' => '12A',
                    'sources' => ['booking_ref' => 'barcode'],
                ]],
            ],
            'boarding_status' => 'completed',
        ]);

        $this->actingAs($admin)
            ->post(route('claims.attachments.apply-boarding-pass', [$claim, $attachment]), [
                'apply_booking_details' => '1',
                'apply_legs' => '1',
            ])
            ->assertRedirect(route('claims.show', $claim));

        $claim->refresh();
        $this->assertSame('ABC123', $claim->booking_ref);
        $this->assertSame('TESTPASSENGER/ALEX', $claim->passenger_name);
        $this->assertSame('1234567890123', $claim->e_ticket_number);
        $this->assertNull($claim->eoc_status);
        $this->assertNull($claim->ai_triage);

        $leg = $claim->legs()->first()->fresh();
        $this->assertSame('BA2490', $leg->flight_number);
        $this->assertSame('LHR', $leg->dep_airport);
        $this->assertSame('FCO', $leg->arr_airport);
        $this->assertSame('2026-12-10', $leg->dep_date->format('Y-m-d'));
        $this->assertNull($leg->eoc_status);
    }
}
