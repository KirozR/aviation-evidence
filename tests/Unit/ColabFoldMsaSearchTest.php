<?php

namespace Tests\Unit;

use App\Services\Research\ColabFoldMsaSearch;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ColabFoldMsaSearchTest extends TestCase
{
    public function test_colabfold_is_disabled_by_default(): void
    {
        config([
            'services.colabfold_msa_search.enabled' => false,
            'services.colabfold_msa_search.key' => 'test-colabfold-key',
        ]);

        Http::fake();

        $result = app(ColabFoldMsaSearch::class)->search('MKTAYIAKQRQISFVKSHFSRQDILDLWIYHTQGYFP');

        $this->assertSame('disabled', $result['status']);
        $this->assertSame([], $result['results']);
        $this->assertStringContainsString('disabled', $result['error']);

        Http::assertNothingSent();
    }

    public function test_colabfold_returns_unavailable_when_enabled_but_key_is_missing(): void
    {
        config([
            'services.colabfold_msa_search.enabled' => true,
            'services.colabfold_msa_search.key' => '',
        ]);

        $result = app(ColabFoldMsaSearch::class)->search('MKTAYIAKQRQISFVKSHFSRQDILDLWIYHTQGYFP');

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['results']);
        $this->assertStringContainsString('not configured', $result['error']);
    }
}
