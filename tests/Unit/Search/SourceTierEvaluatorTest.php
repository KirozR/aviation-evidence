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
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('lufthansa.com'));
        $this->assertSame([1, 'Official'], $this->evaluator->evaluate('www.heathrow.com'));
    }

    public function test_fake_airport_airline_lookalike_domains_are_not_official(): void
    {
        $this->assertNull($this->evaluator->evaluate('fakeairportblog.com'));
        $this->assertNull($this->evaluator->evaluate('evilairportnews.com'));
        $this->assertNull($this->evaluator->evaluate('heathrowfanclub.com'));
        $this->assertNull($this->evaluator->evaluate('lufthansa-fake-club.com'));
        $this->assertNull($this->evaluator->evaluate('flyistanbul.com', ['istanbul']));
        $this->assertNull($this->evaluator->evaluate('flyheathrow-tips.com', ['heathrow']));
        $this->assertNull($this->evaluator->evaluate('washington.com', ['washington']));
        $this->assertNull($this->evaluator->evaluate('heathrow-airport.example.org', ['heathrow']));
    }

    public function test_reputable_subdomains_match_but_lookalikes_do_not(): void
    {
        $this->assertSame([2, 'Reputable'], $this->evaluator->evaluate('news.bbc.co.uk'));
        $this->assertSame([2, 'Reputable'], $this->evaluator->evaluate('m.reuters.com'));
        $this->assertSame([2, 'Reputable'], $this->evaluator->evaluate('sub.reuters.com'));
        $this->assertNull($this->evaluator->evaluate('evilreuters.com'));
        $this->assertNull($this->evaluator->evaluate('notbbc.co.uk'));
        $this->assertNull($this->evaluator->evaluate('fakebbc.com'));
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

    public function test_aggregator_domains_are_untrusted(): void
    {
        $this->assertNull($this->evaluator->evaluate('msn.com'));
        $this->assertNull($this->evaluator->evaluate('www.yahoo.com'));
        $this->assertNull($this->evaluator->evaluate('news.google.com'));
    }

    public function test_learned_domain_uses_learned_tier(): void
    {
        TrustedDomain::create(['domain' => 'learnednews.example', 'tier' => 'Local news']);
        Cache::forget('trusted-domains-map');

        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('learnednews.example'));
        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('sub.learnednews.example'));
        $this->assertTrue($this->evaluator->isTrusted('learnednews.example'));
    }

    public function test_learned_local_tier_wins_over_reputable_list(): void
    {
        TrustedDomain::create(['domain' => 'reuters.com', 'tier' => 'Local news']);
        Cache::forget('trusted-domains-map');

        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('www.reuters.com'));
        $this->assertSame([3, 'Local news'], $this->evaluator->evaluate('news.reuters.com'));
    }
}
