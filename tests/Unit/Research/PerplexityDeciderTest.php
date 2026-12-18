<?php

namespace Tests\Unit\Research;

use App\Services\Research\PerplexityDecider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PerplexityDeciderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_hosted_ai_disabled_returns_error_without_http_call(): void
    {
        config([
            'services.nvidia_ai_enabled' => false,
            'services.nemotron_decision.key' => 'test-key',
        ]);

        $result = (new PerplexityDecider)->decide('Flights at LHR disrupted', [
            'disruption_cause' => ['type' => 'choice', 'instructions' => 'Pick one', 'criteria' => ['strike' => 'yes']],
        ]);

        $this->assertSame('Hosted AI is disabled.', $result['error']);
        $this->assertSame([], $result['answers']);
        Http::assertNothingSent();
    }

    public function test_missing_key_returns_error_without_http_call(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.nemotron_decision.key' => '',
        ]);

        $result = (new PerplexityDecider)->decide('Flights at LHR disrupted', [
            'disruption_cause' => ['type' => 'choice', 'instructions' => 'Pick one', 'criteria' => ['strike' => 'yes']],
        ]);

        $this->assertSame('NVIDIA decision API key not configured.', $result['error']);
        Http::assertNothingSent();
    }

    public function test_empty_state_returns_error_without_http_call(): void
    {
        config([
            'services.nvidia_ai_enabled' => true,
            'services.nemotron_decision.key' => 'test-key',
        ]);

        $result = (new PerplexityDecider)->decide('   ', [
            'disruption_cause' => ['type' => 'choice', 'instructions' => 'Pick one', 'criteria' => ['strike' => 'yes']],
        ]);

        $this->assertSame('Empty state text.', $result['error']);
        Http::assertNothingSent();
    }
}
