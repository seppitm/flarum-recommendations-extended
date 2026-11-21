<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/recommendations.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\Recommendations\Tests\Unit;

use Lcoy\Recommendations\Service\RecommendationsBuilder;
use PHPUnit\Framework\TestCase;

class RecommendationsBuilderTest extends TestCase
{
    private function config(array $overrides = []): array
    {
        return array_merge([
            'cache_ttl'       => 15,
            'recommend_ttl'   => 0,
            'latest_ttl'      => 0,
            'most_viewed_ttl' => 0,
        ], $overrides);
    }

    public function test_column_without_own_ttl_falls_back_to_base(): void
    {
        $this->assertSame(900, RecommendationsBuilder::ttlFor('recommended', $this->config()));
    }

    public function test_own_ttl_overrides_base(): void
    {
        $this->assertSame(1800, RecommendationsBuilder::ttlFor('recommended', $this->config(['recommend_ttl' => 30])));
    }

    public function test_each_column_uses_its_own_setting(): void
    {
        $cfg = $this->config(['latest_ttl' => 1, 'most_viewed_ttl' => 10]);

        $this->assertSame(60, RecommendationsBuilder::ttlFor('latest', $cfg));
        $this->assertSame(600, RecommendationsBuilder::ttlFor('mostViewed', $cfg));
        $this->assertSame(900, RecommendationsBuilder::ttlFor('recommended', $cfg));
    }

    public function test_base_ttl_zero_disables_cache_even_with_column_ttl(): void
    {
        $this->assertSame(
            0,
            RecommendationsBuilder::ttlFor('recommended', $this->config(['cache_ttl' => 0, 'recommend_ttl' => 30]))
        );
    }

    public function test_unknown_column_falls_back_to_base(): void
    {
        $this->assertSame(900, RecommendationsBuilder::ttlFor('unknown', $this->config()));
    }
}
