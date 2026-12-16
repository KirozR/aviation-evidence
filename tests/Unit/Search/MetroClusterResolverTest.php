<?php

namespace Tests\Unit\Search;

use App\Services\Search\MetroClusterResolver;
use PHPUnit\Framework\TestCase;

class MetroClusterResolverTest extends TestCase
{
    private MetroClusterResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new MetroClusterResolver;
    }

    public function test_istanbul_cluster_includes_saw(): void
    {
        $this->assertSame(['IST', 'SAW'], $this->resolver->getCluster('IST'));
        $this->assertSame(['IST', 'SAW'], $this->resolver->getCluster(' saw '));
        $this->assertSame(['SAW'], $this->resolver->getOtherCodes('IST'));
    }

    public function test_london_cluster(): void
    {
        $this->assertContains('LGW', $this->resolver->getCluster('LHR'));
        $this->assertTrue($this->resolver->isInSameCluster('LHR', 'STN'));
        $this->assertFalse($this->resolver->isInSameCluster('LHR', 'FRA'));
    }

    public function test_unknown_airport_resolves_to_itself(): void
    {
        $this->assertSame(['XXX'], $this->resolver->getCluster('XXX'));
        $this->assertSame([], $this->resolver->getOtherCodes('XXX'));
        $this->assertSame([], $this->resolver->getCluster(''));
    }
}
