<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/recommendations.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Lcoy\Recommendations\Service;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Hacker News / Reddit 风格热度算法。
 *
 *   engagement = (comment_count * 2.0) + (participant_count * 3.0) + (view_count * 0.05)
 *   hours      = max(1, hours_since_posted)
 *   score      = engagement / (hours + 2)^gravity
 */
class HotnessCalculator
{
    private const WEIGHT_COMMENT     = 2.0;
    private const WEIGHT_PARTICIPANT = 3.0;
    private const WEIGHT_VIEW        = 0.05;
    private const DEFAULT_GRAVITY    = 1.5;
    private const TIME_OFFSET        = 2.0;

    public static function score(
        int $commentCount,
        int $participantCount,
        int $viewCount,
        Carbon $createdAt,
        float $gravity = self::DEFAULT_GRAVITY,
        ?Carbon $now = null
    ): float {
        $now ??= Carbon::now();

        $engagement = ($commentCount     * self::WEIGHT_COMMENT)
                    + ($participantCount * self::WEIGHT_PARTICIPANT)
                    + ($viewCount        * self::WEIGHT_VIEW);

        $hours = max(1, $createdAt->diffInHours($now));

        return $engagement / pow($hours + self::TIME_OFFSET, $gravity);
    }

    /**
     * 批量计算热度分数。接受 Eloquent Collection（created_at 已是 Carbon 实例，
     * 无需额外解析），返回按 score 降序排列的 id => score 数组。
     */
    public static function rank(Collection $discussions, float $gravity = self::DEFAULT_GRAVITY): array
    {
        $now = Carbon::now();
        $scores = [];

        foreach ($discussions as $d) {
            $scores[$d->id] = self::score(
                (int) $d->comment_count,
                (int) $d->participant_count,
                (int) ($d->view_count ?? 0),
                $d->created_at,
                $gravity,
                $now
            );
        }

        arsort($scores, SORT_NUMERIC);

        return $scores;
    }
}
