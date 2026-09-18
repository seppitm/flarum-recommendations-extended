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

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Lcoy\Recommendations\Service\HotnessCalculator;
use PHPUnit\Framework\TestCase;

/**
 * 热度算法的性质测试：锁定文档化的公式与衰减行为，
 * 防止后续改动（尤其是时间差符号、权重）悄悄破坏排序语义。
 */
final class HotnessCalculatorTest extends TestCase
{
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = Carbon::parse('2026-01-01 12:00:00');
    }

    /**
     * engagement = comments*2.0 + participants*3.0 + views*0.05
     * score      = engagement / (hours + 2)^gravity      （hours >= 1）
     */
    public function test_score_matches_documented_formula(): void
    {
        $expectedEngagement = 10 * 2.0 + 5 * 3.0 + 100 * 0.05; // 40.0
        $expected           = $expectedEngagement / (24 + 2) ** 1.5;

        $actual = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subDay(), 1.5, $this->now);

        self::assertEqualsWithDelta($expected, $actual, 1e-9);
    }

    public function test_score_scales_linearly_with_engagement(): void
    {
        $base   = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subHours(6), 1.5, $this->now);
        $double = HotnessCalculator::score(20, 10, 200, $this->now->copy()->subHours(6), 1.5, $this->now);

        self::assertEqualsWithDelta($base * 2, $double, 1e-9);
    }

    public function test_older_discussions_score_lower(): void
    {
        $fresh = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subHour(), 1.5, $this->now);
        $day   = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subDay(), 1.5, $this->now);
        $week  = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subWeek(), 1.5, $this->now);

        self::assertGreaterThan($day, $fresh);
        self::assertGreaterThan($week, $day);
    }

    /**
     * hours = max(1, ...)：刚发布（甚至时间在未来，如时区/时钟偏差）的帖子
     * 不得被放大成无穷大，也不得出现负数或 NaN。
     */
    public function test_time_is_clamped_to_at_least_one_hour(): void
    {
        $oneHourAgo = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subHour(), 1.5, $this->now);
        $justNow    = HotnessCalculator::score(10, 5, 100, $this->now->copy(), 1.5, $this->now);
        $future     = HotnessCalculator::score(10, 5, 100, $this->now->copy()->addHours(5), 1.5, $this->now);

        self::assertSame($oneHourAgo, $justNow);
        self::assertSame($oneHourAgo, $future);
        self::assertTrue(is_finite($future) && $future > 0);
    }

    public function test_zero_engagement_scores_zero(): void
    {
        self::assertSame(0.0, HotnessCalculator::score(0, 0, 0, $this->now->copy()->subDay(), 1.5, $this->now));
    }

    public function test_higher_gravity_decays_faster(): void
    {
        $low  = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subDay(), 1.0, $this->now);
        $high = HotnessCalculator::score(10, 5, 100, $this->now->copy()->subDay(), 2.5, $this->now);

        self::assertLessThan($low, $high);
    }

    public function test_participant_weight_exceeds_comment_weight(): void
    {
        $fromComments     = HotnessCalculator::score(10, 0, 0, $this->now->copy()->subHours(2), 1.5, $this->now);
        $fromParticipants = HotnessCalculator::score(0, 10, 0, $this->now->copy()->subHours(2), 1.5, $this->now);

        self::assertGreaterThan($fromComments, $fromParticipants);
    }

    public function test_rank_returns_scores_keyed_by_id_descending(): void
    {
        $ranked = HotnessCalculator::rank(new Collection([
            $this->discussion(101, 0, 0, 0, -1),
            $this->discussion(102, 50, 9, 900, -2),
            $this->discussion(103, 5, 2, 100, -3),
        ]), 1.5);

        self::assertSame([102, 103, 101], array_keys($ranked));

        $scores = array_values($ranked);
        self::assertGreaterThanOrEqual($scores[1], $scores[0]);
        self::assertGreaterThanOrEqual($scores[2], $scores[1]);
    }

    public function test_rank_handles_empty_collection(): void
    {
        self::assertSame([], HotnessCalculator::rank(new Collection(), 1.5));
    }

    private function discussion(int $id, int $comments, int $participants, int $views, int $hourOffset): object
    {
        return (object) [
            'id'                => $id,
            'comment_count'     => $comments,
            'participant_count' => $participants,
            'view_count'        => $views,
            'created_at'        => $this->now->copy()->addHours($hourOffset),
        ];
    }
}
