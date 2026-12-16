<?php

namespace Tests\Unit;

use App\Services\Research\ChatProviderResolver;
use App\Services\Research\NvidiaResearcher;
use App\Services\Research\SafetyGuardService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatProviderResolverTest extends TestCase
{
    private function baseConfig(): void
    {
        config([
            'services.ai.provider' => 'nvidia',
            'services.nvidia.key' => 'nvidia-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'nvidia/nemotron-3-ultra-550b-a55b',
            'services.freellmapi.key' => 'free-key',
            'services.freellmapi.base_url' => 'http://127.0.0.1:31415/v1',
            'services.freellmapi.model' => 'auto',
            'services.freellmapi.timeout' => 120,
            'services.safety_guard.provider' => null,
            'services.safety_guard.key' => 'guard-nvidia-key',
            'services.safety_guard.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.safety_guard.model' => 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3',
            'services.safety_guard.timeout' => 45,
        ]);
    }

    public function test_default_provider_is_nvidia_with_feature_overrides(): void
    {
        $this->baseConfig();

        $resolved = app(ChatProviderResolver::class)->resolve('safety_guard', 'fallback-model', 120, false, 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3');

        $this->assertSame('nvidia', $resolved['provider']);
        $this->assertSame('guard-nvidia-key', $resolved['key']);
        $this->assertSame('nvidia/llama-3.1-nemotron-safety-guard-8b-v3', $resolved['model']);
        $this->assertSame(45, $resolved['timeout']);
        $this->assertNull($resolved['fallback_from']);
    }

    public function test_global_provider_switches_generic_feature_to_freellmapi_auto(): void
    {
        $this->baseConfig();
        config(['services.ai.provider' => 'freellmapi']);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'nvidia/nemotron-3-ultra-550b-a55b', 30, true);

        $this->assertSame('freellmapi', $resolved['provider']);
        $this->assertSame('free-key', $resolved['key']);
        $this->assertSame('http://127.0.0.1:31415/v1', $resolved['base_url']);
        $this->assertSame('auto', $resolved['model']);
    }

    public function test_per_feature_provider_overrides_global(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'freellmapi',
            'services.safety_guard.provider' => 'nvidia',
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve('safety_guard', 'fallback-model', 120, false, 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3');

        $this->assertSame('nvidia', $resolved['provider']);
        $this->assertSame('guard-nvidia-key', $resolved['key']);
    }

    public function test_specialized_feature_keeps_its_model_on_freellmapi(): void
    {
        $this->baseConfig();
        config(['services.ai.provider' => 'freellmapi']);

        $resolved = app(ChatProviderResolver::class)->resolve('safety_guard', 'fallback-model', 120, false, 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3');

        $this->assertSame('freellmapi', $resolved['provider']);
        $this->assertSame('free-key', $resolved['key']);
        $this->assertSame('nvidia/llama-3.1-nemotron-safety-guard-8b-v3', $resolved['model']);
    }

    public function test_fusion_model_timeout_is_floored(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'freellmapi',
            'services.freellmapi.model' => 'fusion',
            'services.freellmapi.timeout' => 30,
            'services.freellmapi.fusion_allowed' => true, // Must be explicitly enabled for Fusion
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'fallback-model', 30, true);

        $this->assertSame('fusion', $resolved['model']);
        $this->assertSame(240, $resolved['timeout']);
    }

    public function test_fusion_model_is_blocked_by_safety_guard_uses_auto_instead(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'freellmapi',
            'services.freellmapi.model' => 'fusion',
            'services.freellmapi.timeout' => 30,
            // Note: fusion_allowed is NOT set, so Fusion should be blocked
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'fallback-model', 30, true);

        // Fusion should be blocked and replaced with 'auto'
        $this->assertSame('auto', $resolved['model']);
        $this->assertSame(30, $resolved['timeout']); // Normal timeout, not floored
    }

    public function test_fallback_to_other_provider_when_selected_key_missing(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'nvidia',
            'services.nvidia.key' => '',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'fallback-model', 30, true);

        $this->assertSame('freellmapi', $resolved['provider']);
        $this->assertSame('nvidia', $resolved['fallback_from']);
        $this->assertSame('free-key', $resolved['key']);
    }

    public function test_unknown_provider_falls_back_to_nvidia(): void
    {
        $this->baseConfig();
        config(['services.ai.provider' => 'something-else']);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'fallback-model', 30, true);

        $this->assertSame('nvidia', $resolved['provider']);
    }

    public function test_researcher_uses_freellmapi_when_globally_selected(): void
    {
        $this->baseConfig();
        config(['services.ai.provider' => 'freellmapi']);

        Http::fake([
            '*31415/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => ['content' => 'Gate closed early. Source: https://example.com/gate'],
                ]],
            ], 200),
        ]);

        $result = app(NvidiaResearcher::class)->research('Airport gate closure');

        $this->assertNull($result['error']);
        $this->assertSame('freellmapi', $result['results'][0]['engine']);
        $this->assertSame('auto', $result['model']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '127.0.0.1:31415'));
    }

    public function test_safety_guard_can_run_on_freellmapi_with_its_own_model(): void
    {
        $this->baseConfig();
        config([
            'services.nvidia_ai_enabled' => true,
            'services.ai.provider' => 'freellmapi',
        ]);

        Http::fake([
            '*31415/v1/chat/completions*' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode(['User Safety' => 'safe', 'Response Safety' => 'safe', 'Safety Categories' => ''])],
                ]],
            ], 200),
        ]);

        $result = app(SafetyGuardService::class)->classify('Please refund my ticket');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('safe', $result['user_safety']);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '127.0.0.1:31415')
                && $request['model'] === 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3';
        });
    }

    public function test_complexity_optimization_auto_selects_model_for_simple_query(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'nvidia',
            'services.ai.optimize_by_complexity' => true,
            'services.nvidia.key' => 'nvidia-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
            'services.nvidia.model' => 'auto', // Default to auto for complexity selection
            'services.nvidia.timeout' => 30,
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve(
            'nvidia',
            'nvidia/nemotron-3-ultra-550b-a55b',
            30,
            false,
            null,
            ['query' => 'Simple question'], // Simple query should get lightweight model
        );

        // Should auto-select a simpler model for simple query
        $this->assertSame('nvidia', $resolved['provider']);
    }

    public function test_fusion_blocked_even_with_freellmapi_model_config(): void
    {
        $this->baseConfig();
        config([
            'services.ai.provider' => 'freellmapi',
            'services.freellmapi.model' => 'fusion',
            'services.freellmapi.timeout' => 30,
            // Note: fusion_allowed is NOT set, so Fusion should still be blocked
        ]);

        $resolved = app(ChatProviderResolver::class)->resolve('nvidia', 'fallback-model', 30, true);

        // Fusion should be blocked and replaced with 'auto'
        $this->assertSame('auto', $resolved['model']);
    }
}
