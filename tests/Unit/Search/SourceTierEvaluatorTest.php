<?php

namespace Tests\Unit\Search;

use App\Models\TrustedDomain;
use App\Services\Search\SourceTierEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SourceTierEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private SourceTierEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->evaluator = new SourceTierEvaluator;
    }

    public function test_official_domains_are_tier_one(): void
    {
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('www.example.gov.uk'));
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('caa.co.uk'));
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('news.lufthansa.com'));
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('flyistanbul.com', ['istanbul']));
    }

    public function test_reputable_and_local_domains(): void
    {
        $this->assertSame([2, 'Reputable'], $this->evaluator->evaluate('www.reuters.com'));
        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('wjla.com'));
    }

    public function test_wikipedia_is_always_excluded_even_when_learned(): void
    {
        TrustedDomain::register('en.wikipedia.org', 'Official');
        Cache::forget('trusted-domains-map');

        $this->assertNull($this->evaluator->evaluate('en.wikipedia.org'));
        $this->assertNull($this->evaluator->evaluate('wikipedia.org'));
    }

    public function test_unknown_and_empty_domains_are_untrusted(): void
    {
        $this->assertNull($this->evaluator->evaluate('unknown-travel-news.example.com'));
        $this->assertNull($this->evaluator->evaluate(''));
        $this->assertFalse($this->evaluator->isTrusted('unknown-travel-news.example.com'));
    }

    public function test_learned_domain_uses_learned_tier(): void
    {
        TrustedDomain::create(['domain' => 'learnednews.example', 'tier' => 'Local news']);
        Cache::forget('trusted-domains-map');

        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('learnednews.example'));
        $this->assertTrue($this->evaluator->isTrusted('learnednews.example'));
    }
}
