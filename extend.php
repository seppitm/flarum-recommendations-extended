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
use Lcoy\Recommendations\Api\Controller\ListRecommendationsController;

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
        ->default('lcoy-recommendations.recommend_count', 5)
        ->default('lcoy-recommendations.recommend_gravity', 1.5)
        ->default('lcoy-recommendations.latest_count', 5)
        ->default('lcoy-recommendations.most_viewed_count', 5)
        ->default('lcoy-recommendations.most_viewed_min_views', 0)
        ->default('lcoy-recommendations.cache_ttl', 15),

    // 新帖发布时清除最新栏目缓存；标题变更、隐藏/删除/恢复时清除全部栏目缓存
    (new Extend\Event())
        ->listen(Started::class, function () {
            ListRecommendationsController::cacheForget(
                ListRecommendationsController::CACHE_KEY_LATEST
            );
        })
        ->listen(Renamed::class, [ListRecommendationsController::class, 'invalidateAll'])
        ->listen(Hidden::class, [ListRecommendationsController::class, 'invalidateAll'])
        ->listen(Deleted::class, [ListRecommendationsController::class, 'invalidateAll'])
        ->listen(Restored::class, [ListRecommendationsController::class, 'invalidateAll']),
];
