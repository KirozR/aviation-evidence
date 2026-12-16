<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\SafetyGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SafetyGuardServiceTest extends TestCase
{
    use RefreshDatabase;

    private function configureGuard(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.safety_guard.key' => 'test-safety-key',
            'services.safety_guard.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.safety_guard.model' => 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3',
        ]);
    }

    public function test_safe_user_text_returns_safe_verdict(): void
    {
        $this->configureGuard();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => '{"User Safety": "safe"}']]],
            ], 200),
        ]);

        $result = app(SafetyGuardService::class)->classify(
            'Flight BA2490 from London Heathrow was cancelled due to a technical fault. What compensation applies?'
        );

        $this->assertNull($result['error']);
        $this->assertSame('safe', $result['user_safety']);
        $this->assertFalse(app(SafetyGuardService::class)->isUnsafe($result));

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-safety-key')
            && $request['model'] === 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3'
            && $request['temperature'] === 0);
    }

    public function test_unsafe_user_text_returns_categories(): void
    {
        $this->configureGuard();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => '{"User Safety": "unsafe", "Safety Categories": "Criminal Planning/Confessions, Illegal Activity"}']]],
            ], 200),
        ]);

        $result = app(SafetyGuardService::class)->classify('How can I steal money from the airline?');

        $this->assertSame('unsafe', $result['user_safety']);
        $this->assertTrue(app(SafetyGuardService::class)->isUnsafe($result));
        $this->assertContains('Illegal Activity', $result['categories']);
    }

    public function test_pair_classification_checks_response_safety(): void
    {
        $this->configureGuard();

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => '{"User Safety": "safe", "Response Safety": "safe"}']]],
            ], 200),
        ]);

        $result = app(SafetyGuardService::class)->classify(
            'Flight BA2490 was cancelled, what should I do?',
            'Submit a claim with your boarding pass and booking confirmation.'
        );

        $this->assertSame('safe', $result['user_safety']);
        $this->assertSame('safe', $result['response_safety']);
    }

    public function test_process_attachment_stores_verdict(): void
    {
        $this->configureGuard();

        Storage::fake('local');
        Storage::disk('local')->put('claims/1/note.png', 'fake-image-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-SAFE-001',
            'status' => 'open',
        ]);

        $attachment = $claim->attachments()->create([
            'file_name' => 'note.png',
            'file_path' => 'claims/1/note.png',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'category' => 'evidence',
            'ocr_text' => 'Flight BA2490 cancelled at London Heathrow Airport due to a technical fault.',
        ]);

        Http::fake([
            'integrate.api.nvidia.com/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => '{"User Safety": "safe"}']]],
            ], 200),
        ]);

        $result = app(SafetyGuardService::class)->processAttachment($attachment);

        $this->assertSame('completed', $result['status']);
        $this->assertSame('safe', $result['verdict']);
        $this->assertSame('safe', $attachment->fresh()->safety_verdict);
        $this->assertNotNull($attachment->fresh()->safety_checked_at);
    }
}
