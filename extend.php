<?php

/*
 * This file is part of lcoy/recommendations.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\Recommendations;

use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Hidden;
use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Restored;
use Flarum\Discussion\Event\Started;
use Flarum\Extend;
use Flarum\Post\Event as PostEvent;
use Flarum\Settings\Event\Saved as SettingsSaved;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Queue\Queue;
use Lcoy\Recommendations\Api\Controller\ListRecommendationsController;
use Lcoy\Recommendations\Console\WarmRecommendationsCommand;
use Lcoy\Recommendations\Job\WarmRecommendations;
use Lcoy\Recommendations\Service\RecommendationsBuilder;

/**
 * 失效 + 预热：先清键再入队，顺序反过来会出现「任务写完又被事件删掉」。
 *
 * 5 分钟窗口内的多次事件只入队一次；缓存不可用时退回直接入队（任务幂等）。
 * 队列驱动为 sync 时 push 会内联执行，发生在触发事件的写请求里，不阻塞读请求。
 *
 * @param string[] $columns 空数组表示三栏全部
 */
$refresh = function (array $columns = []): void {
    RecommendationsBuilder::forget($columns ?: null);

    try {
        $isFirst = resolve(CacheRepository::class)
            ->add(RecommendationsBuilder::KEY_PREFIX.'warm-lock', 1, 300);
    } catch (\Throwable) {
        $isFirst = true;
    }

    if ($isFirst) {
        resolve(Queue::class)->push(new WarmRecommendations($columns));
    }
};

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->content(function (\Flarum\Frontend\Document $document, \Psr\Http\Message\ServerRequestInterface $request) {
            // 仅首页注入 payload：'default' = '/' 根路径，'index' = '/all' 列表页
            // （FoF widgets 前端只在 index 路由渲染，两入口都需覆盖以免退化为 XHR）
            $routeName = $request->getAttribute('routeName');
            if (in_array($routeName, ['default', 'index'], true)) {
                try {
                    $data = resolve(ListRecommendationsController::class)->getFromCache();
                    if ($data) {
                        $document->payload['lcoy-recommendations-data'] = $data;
                    }
                } catch (\Throwable $e) {
                    // 缓存查询失败不应阻塞页面渲染
                }
            }
        }),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\Routes('api'))
        ->get('/lcoy-recommendations', 'lcoy-recommendations.list', ListRecommendationsController::class),

    (new Extend\Settings())
        ->default('lcoy-recommendations.hot_count', 10)
        ->default('lcoy-recommendations.latest_count', 5)
        ->default('lcoy-recommendations.most_viewed_count', 5)
        ->default('lcoy-recommendations.most_viewed_min_views', 0)
        ->default('lcoy-recommendations.cache_ttl', 15)
        // 栏目级 TTL：0 表示跟随 cache_ttl，默认行为与仅用 cache_ttl 时完全一致
        ->default('lcoy-recommendations.recommend_ttl', 0)
        ->default('lcoy-recommendations.latest_ttl', 0)
        ->default('lcoy-recommendations.most_viewed_ttl', 0),

    // 新帖发布只影响最新栏；标题变更、隐藏/删除/恢复影响全部栏目。
    // 设置变更（TTL、条数、重力因子等）同样立即失效并重新预热。
    (new Extend\Event())
        ->listen(Started::class, fn () => $refresh(['latest', 'recommended']))
        ->listen(PostEvent\Posted::class, fn () => RecommendationsBuilder::forget(['recommended']))
        ->listen(PostEvent\Hidden::class, fn () => RecommendationsBuilder::forget(['recommended']))
        ->listen(PostEvent\Restored::class, fn () => RecommendationsBuilder::forget(['recommended']))
        ->listen(PostEvent\Deleted::class, fn () => RecommendationsBuilder::forget(['recommended']))
        ->listen(Renamed::class, fn () => $refresh())
        ->listen(Hidden::class, fn () => $refresh())
        ->listen(Deleted::class, fn () => $refresh())
        ->listen(Restored::class, fn () => $refresh())
        ->listen(SettingsSaved::class, function (SettingsSaved $event) use ($refresh) {
            foreach (array_keys($event->settings) as $key) {
                if (str_starts_with($key, 'lcoy-recommendations.')) {
                    $refresh();

                    return;
                }
            }
        }),

    // 定时预热：调度间隔应不大于最短的栏目 TTL，避免缓存先过期再补。
    // 依赖 cron 执行 `php flarum schedule:run`。
    (new Extend\Console())
        ->command(WarmRecommendationsCommand::class)
        ->schedule(WarmRecommendationsCommand::class, function (Event $event) {
            $event->everyFifteenMinutes();
        }),
];
