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

namespace Lcoy\Recommendations\Console;

use Flarum\Console\AbstractCommand;
use Lcoy\Recommendations\Job\WarmRecommendations;
use Lcoy\Recommendations\Service\RecommendationsBuilder;
use Illuminate\Contracts\Queue\Queue;
use Symfony\Component\Console\Input\InputOption;

/**
 * 由调度器定期执行（每 15 分钟），也可在部署或清缓存后手动运行：
 *
 *   php flarum recommendations:warm          # 入队（需 queue:work）
 *   php flarum recommendations:warm --sync   # 当前进程直接构建
 */
class WarmRecommendationsCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this
            ->setName('recommendations:warm')
            ->addOption('sync', null, InputOption::VALUE_NONE, '在当前进程内直接构建，不经队列')
            ->setDescription('重新构建推荐小组件的三栏缓存');
    }

    protected function fire(): int
    {
        if ($this->input->getOption('sync')) {
            resolve(RecommendationsBuilder::class)->warm(null, true);
            $this->info('推荐小组件缓存已重建。');

            return 0;
        }

        resolve(Queue::class)->push(new WarmRecommendations());
        $this->info('预热任务已入队。');

        return 0;
    }
}
