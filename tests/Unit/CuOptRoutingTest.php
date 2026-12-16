<?php

namespace Tests\Unit;

use App\Services\Optimization\CuOptRouting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CuOptRoutingTest extends TestCase
{
    public function test_cuopt_accepts_submission_and_polls_async_result(): void
    {
        config([
            'services.cuopt.enabled' => true,
            'services.cuopt.key' => 'test-cuopt-key',
            'services.cuopt.invoke_url' => 'https://optimize.api.nvidia.com/v1/nvidia/cuopt',
            'services.cuopt.status_url' => 'https://optimize.api.nvidia.com/v1/status/',
            'services.cuopt.poll_interval' => 0,
            'services.cuopt.poll_attempts' => 3,
        ]);

        Http::fake([
            'optimize.api.nvidia.com/v1/nvidia/cuopt' => Http::response([], 202, [
                'NVCF-REQID' => 'req-cuopt-123',
            ]),
            'optimize.api.nvidia.com/v1/status/req-cuopt-123' => Http::response([
                'status' => 'completed',
                'routes' => ['veh-1' => [0, 1]],
            ], 200),
        ]);

        $result = app(CuOptRouting::class)->optimize([
            'action' => 'cuOpt_OptimizedRouting',
            'data' => ['solver_config' => ['time_limit' => 1]],
        ]);

        $this->assertNull($result['error']);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('req-cuopt-123', $result['request_id']);
        $this->assertSame([0, 1], $result['result']['routes']['veh-1']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-cuopt-key')
            && $request->url() === 'https://optimize.api.nvidia.com/v1/nvidia/cuopt');
    }

    public function test_cuopt_returns_unavailable_when_enabled_but_key_is_missing(): void
    {
        config([
            'services.cuopt.enabled' => true,
            'services.cuopt.key' => '',
        ]);

        $result = app(CuOptRouting::class)->optimize([
            'action' => 'cuOpt_OptimizedRouting',
            'data' => [],
        ]);

        $this->assertSame('unavailable', $result['status']);
        $this->assertStringContainsString('not configured', $result['error']);
    }

    public function test_cuopt_is_disabled_by_default_even_with_a_key(): void
    {
        config([
            'services.cuopt.enabled' => false,
            'services.cuopt.key' => 'test-cuopt-key',
        ]);

        Http::fake();

        $result = app(CuOptRouting::class)->optimize([
            'action' => 'cuOpt_OptimizedRouting',
            'data' => [],
        ]);

        $this->assertSame('disabled', $result['status']);
        $this->assertStringContainsString('disabled', $result['error']);

        Http::assertNothingSent();
    }
}
