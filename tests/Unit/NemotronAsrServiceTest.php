<?php

namespace Tests\Unit;

use App\Models\Claim;
use App\Services\Research\NemotronAsrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NemotronAsrServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeAttachment(string $path = 'claims/1/call.wav', string $mime = 'audio/wav')
    {
        Storage::fake('local');
        Storage::disk('local')->put($path, 'fake-wav-bytes');

        $claim = Claim::create([
            'internal_id' => 'TST-ASR-001',
            'status' => 'open',
        ]);

        return $claim->attachments()->create([
            'file_name' => basename($path),
            'file_path' => $path,
            'mime_type' => $mime,
            'file_size' => 14,
            'category' => 'audio',
        ]);
    }

    public function test_asr_sidecar_transcript_is_saved_to_attachment(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'asr-fake-').'.py';
        file_put_contents($script, <<<'PY'
            import json
            print(json.dumps({
                "status": "completed",
                "transcript": "Flight BA2490 cancelled at London Heathrow Airport",
                "segments": [{"transcript": "Flight BA2490 cancelled at London Heathrow Airport", "is_final": True}],
                "language": "en-US",
                "error": None,
            }))
            PY);

        config([
            'services.nvidia_ai_enabled' => true,
            'services.nemotron_asr.key' => 'test-asr-key',
            'services.nemotron_asr.python' => 'python',
            'services.nemotron_asr.script' => $script,
            'services.nemotron_asr.language' => 'en-US',
        ]);

        $attachment = $this->makeAttachment();

        try {
            $result = app(NemotronAsrService::class)->processAttachment($attachment);
        } finally {
            @unlink($script);
        }

        $this->assertNull($result['error']);
        $this->assertSame('Flight BA2490 cancelled at London Heathrow Airport', $result['transcript']);
        $this->assertStringContainsString('Heathrow', $attachment->fresh()->transcript);
        $this->assertNotNull($attachment->fresh()->transcript_processed_at);
    }

    public function test_asr_reports_missing_key_without_running_sidecar(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.nemotron_asr.key' => '',
            'services.nvidia.key' => '',
        ]);

        $attachment = $this->makeAttachment('claims/1/call2.wav');

        $result = app(NemotronAsrService::class)->processAttachment($attachment);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('not configured', $result['error']);
        $this->assertNotNull($attachment->fresh()->transcript_processed_at);
    }
}
