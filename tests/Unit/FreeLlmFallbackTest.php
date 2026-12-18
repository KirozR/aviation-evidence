<?php

namespace Tests\Unit;

use App\Services\Research\NvidiaResearcher;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FreeLlmFallbackTest extends TestCase
{
    public function test_freellmapi_answers_when_nvidia_key_missing(): void
    {
        config([
            'services.nvidia.key' => '',
            'services.freellmapi.key' => 'test-free-key',
            'services.freellmapi.base_url' => 'http://127.0.0.1:31415/v1',
            'services.freellmapi.model' => 'auto',
        ]);

        Http::fake([
            '*31415/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => ['content' => 'Heathrow disruption was caused by a security staff strike. Source: https://example.com/heathrow-strike'],
                ]],
            ], 200),
        ]);

        $result = app(NvidiaResearcher::class)->research('Heathrow Airport strike disruption');

        $this->assertNull($result['error']);
        $this->assertNotEmpty($result['results']);
        $this->assertSame('freellmapi', $result['results'][0]['engine']);
        $this->assertStringContainsString('https://example.com/heathrow-strike', $result['results'][0]['content']);
    }

    public function test_no_keys_anywhere_returns_original_error(): void
    {
        config([
            'services.nvidia.key' => '',
            'services.freellmapi.key' => '',
        ]);

        Http::fake();

        $result = app(NvidiaResearcher::class)->research('Heathrow Airport strike disruption');

        $this->assertNotNull($result['error']);
        $this->assertStringContainsString('NVIDIA_API_KEY not configured', $result['error']);
        Http::assertSentCount(0);
    }
}
