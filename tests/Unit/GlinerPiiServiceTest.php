<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\GlinerPiiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GlinerPiiServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_gliner_redacts_entities_by_span(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.gliner_pii.key' => 'test-gliner-key',
            'services.gliner_pii.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.gliner_pii.model' => 'fastino/gliner2-pii',
            'services.gliner_pii.labels' => ['person', 'email'],
            'services.gliner_pii.threshold' => 0.3,
        ]);

        $content = json_encode(['entities' => [
            ['text' => 'John Smith', 'label' => 'person', 'start' => 10, 'end' => 20, 'score' => 0.986],
            ['text' => 'john.smith@example.com', 'label' => 'email', 'start' => 49, 'end' => 72, 'score' => 0.999],
        ]]);

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
            ], 200),
        ]);

        $result = app(GlinerPiiService::class)->redactText(
            'Passenger John Smith booked flight BA2490. Email john.smith@example.com'
        );

        $this->assertNull($result['error']);
        $this->assertStringContainsString('[PERSON]', $result['redacted']);
        $this->assertStringContainsString('[EMAIL]', $result['redacted']);
        $this->assertStringNotContainsString('John Smith', $result['redacted']);
        $this->assertStringNotContainsString('john.smith@example.com', $result['redacted']);
        $this->assertCount(2, $result['entities']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-gliner-key')
            && $request['model'] === 'fastino/gliner2-pii'
            && $request['labels'] === ['person', 'email']);
    }

    public function test_process_attachment_stores_redacted_copies(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.gliner_pii.key' => 'test-gliner-key',
            'services.gliner_pii.labels' => ['person'],
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/note.png', 'fake-image-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-PII-001',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'note.png',
            'file_path' => 'claims/1/note.png',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'category' => 'evidence',
            'ocr_text' => 'Passenger John Smith booked flight BA2490. Email john.smith@example.com',
        ]);

        $content = json_encode(['entities' => [
            ['text' => 'John Smith', 'label' => 'person', 'start' => 10, 'end' => 20, 'score' => 0.986],
        ]]);

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
            ], 200),
        ]);

        $result = app(GlinerPiiService::class)->processAttachment($attachment);

        $this->assertSame('completed', $result['status']);
        $fresh = $attachment->fresh();
        $this->assertStringContainsString('[PERSON]', $fresh->ocr_text_redacted);
        $this->assertNotNull($fresh->pii_entities);
        $this->assertNotNull($fresh->pii_processed_at);
        // Original extracted text is preserved for authorized claim users.
        $this->assertStringContainsString('John Smith', $fresh->ocr_text);
    }

    public function test_missing_key_returns_clear_error(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.gliner_pii.key' => '',
            'services.nvidia.key' => '',
        ]);

        $result = app(GlinerPiiService::class)->redactText('Passenger John Smith');

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('not configured', $result['error']);
        $this->assertSame([], $result['entities']);
    }
}
