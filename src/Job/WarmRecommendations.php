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

namespace Lcoy\Recommendations\Job;

use Flarum\Queue\AbstractJob;
use Lcoy\Recommendations\Service\RecommendationsBuilder;

/**
 * 异步预热推荐缓存，把冷构建从用户读请求里挪走。
 *
 * - 队列驱动为 database/redis 时完全异步；
 * - 驱动为 sync（未配置队列）时会在触发它的写请求（发帖、隐藏、改设置）里内联执行，
 *   不会阻塞任何读请求；
 * - 任务失败只记日志：下一次读请求的冷构建会自然补上，不影响渲染。
 */
class WarmRecommendations extends AbstractJob
{
    public int $tries = 1;
    public int $timeout = 120;

    /** @param string[] $columns 空数组表示三栏全部 */
    public function __construct(private readonly array $columns = [])
    {
        parent::__construct();
    }

    public function handle(): void
    {
        try {
            resolve(RecommendationsBuilder::class)->warm($this->columns ?: null);
        } catch (\Throwable $e) {
            resolve('log')->warning('[lcoy/recommendations] 预热失败：'.$e->getMessage());
        }
    }
}
