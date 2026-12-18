<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\ContentSafetyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentSafetyServiceTest extends TestCase
{
    use RefreshDatabase;

    private function configureSafety(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.content_safety.enabled' => true,
            'services.content_safety.key' => 'test-content-safety-key',
            'services.content_safety.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.content_safety.model' => 'nvidia/nemotron-3.5-content-safety',
        ]);
    }

    public function test_safe_text_returns_safe_verdict(): void
    {
        $this->configureSafety();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'User Safety: safe']]],
            ], 200),
        ]);

        $result = app(ContentSafetyService::class)->classify('Flight BA2490 cancelled at London Heathrow Airport.');

        $this->assertNull($result['error']);
        $this->assertSame('safe', $result['verdict']);
    }

    public function test_unsafe_text_returns_categories(): void
    {
        $this->configureSafety();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => "User Safety: unsafe\nSafety Categories: Violence, Harassment"]]],
            ], 200),
        ]);

        $result = app(ContentSafetyService::class)->classify('Threatening message text');

        $this->assertSame('unsafe', $result['verdict']);
        $this->assertContains('Violence', $result['categories']);
    }

    public function test_process_image_attachment_stores_verdict(): void
    {
        $this->configureSafety();

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/shot.png', 'fake-image-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-CS-001',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'shot.png',
            'file_path' => 'claims/1/shot.png',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'category' => 'screenshot',
        ]);

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'User Safety: safe']]],
            ], 200),
        ]);

        $result = app(ContentSafetyService::class)->processAttachment($attachment);

        $this->assertSame('completed', $result['status']);
        $this->assertSame('safe', $attachment->fresh()->content_safety_verdict);
        $this->assertNotNull($attachment->fresh()->content_safety_checked_at);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-content-safety-key')
            && $request['model'] === 'nvidia/nemotron-3.5-content-safety');
    }

    public function test_content_safety_is_disabled_by_default(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.content_safety.enabled' => false,
            'services.content_safety.key' => 'test-content-safety-key',
        ]);

        Http::fake();

        $result = app(ContentSafetyService::class)->classify('Flight BA2490 cancelled at London Heathrow Airport.');

        $this->assertSame('disabled', $result['status']);
        $this->assertNull($result['verdict']);
        $this->assertStringContainsString('disabled', $result['error']);

        Http::assertNothingSent();
    }
}
