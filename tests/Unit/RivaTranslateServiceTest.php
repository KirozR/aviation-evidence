<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\RivaTranslateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RivaTranslateServiceTest extends TestCase
{
    use RefreshDatabase;

    private function configureTranslate(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.riva_translate.key' => 'test-riva-key',
            'services.riva_translate.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.riva_translate.model' => 'nvidia/riva-translate-4b-instruct-v2',
            'services.riva_translate.target_language' => 'en',
        ]);
    }

    public function test_german_text_is_translated_with_detected_pair(): void
    {
        $this->configureTranslate();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Ladies and gentlemen, your flight BA2490 was cancelled due to a technical defect.']]],
            ], 200),
        ]);

        $result = app(RivaTranslateService::class)->translate(
            'Sehr geehrte Damen und Herren, Ihr Flug BA2490 wurde wegen eines technischen Defekts gestrichen.'
        );

        $this->assertNull($result['error']);
        $this->assertSame('de', $result['source_language']);
        $this->assertStringContainsString('flight BA2490 was cancelled', $result['translated']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-riva-key')
            && $request['model'] === 'nvidia/riva-translate-4b-instruct-v2'
            && $request['messages'][0]['content'] === 'de-en'
            && $request['temperature'] === 0);
    }

    public function test_english_text_is_skipped_without_api_call(): void
    {
        $this->configureTranslate();

        Http::fake();

        $text = 'Flight BA2490 was cancelled due to a technical fault and passengers were rebooked.';
        $result = app(RivaTranslateService::class)->translate($text);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame($text, $result['translated']);
        Http::assertSentCount(0);
    }

    public function test_process_attachment_stores_translation(): void
    {
        $this->configureTranslate();

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/letter.png', 'fake-image-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-TR-001',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'letter.png',
            'file_path' => 'claims/1/letter.png',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'category' => 'document',
            'ocr_text' => 'Sehr geehrte Damen und Herren, Ihr Flug BA2490 wurde gestrichen.',
        ]);

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Ladies and gentlemen, your flight BA2490 was cancelled.']]],
            ], 200),
        ]);

        $result = app(RivaTranslateService::class)->processAttachment($attachment);

        $this->assertSame('completed', $result['status']);
        $fresh = $attachment->fresh();
        $this->assertSame('Ladies and gentlemen, your flight BA2490 was cancelled.', $fresh->ocr_text_translated);
        $this->assertSame('de', $fresh->translation_source_language);
        $this->assertNotNull($fresh->translation_processed_at);
        // Original extracted text is preserved.
        $this->assertStringContainsString('gestrichen', $fresh->ocr_text);
    }

    public function test_missing_key_returns_clear_error(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.riva_translate.key' => '',
            'services.nvidia.key' => '',
        ]);

        $result = app(RivaTranslateService::class)->translate(
            'Sehr geehrte Damen und Herren, Ihr Flug wurde gestrichen.'
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('not configured', $result['error']);
    }
}
