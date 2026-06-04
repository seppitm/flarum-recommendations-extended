<?php

/*
 * This file is part of lcoy/recommendations.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Lcoy\Recommendations;

use Flarum\Extend;
use Lcoy\Recommendations\Api\Controller\ListRecommendationsController;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->content(function (\Flarum\Frontend\Document $document, \Psr\Http\Message\ServerRequestInterface $request) {
            // 只在可能显示 widget 的页面注入 payload，避免在讨论详情页、
            // 用户主页等页面无谓增加 payload 体积和一次缓存查询。
            // Flarum 2.x: 论坛首页/标签页共用 'index' 路由。
            $routeName = $request->getAttribute('routeName');
            if ($routeName === 'index') {
                $data = resolve(ListRecommendationsController::class)->getFromCache($request);
                if ($data) {
                    $document->payload['lcoy-recommendations-data'] = $data;
                }
            }
        }),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->content(function (\Flarum\Frontend\Document $document) {
            if (isset($document->payload['extensions']['lcoy-recommendations']['extra']['flarum-extension']['category'])) {
                $document->payload['extensions']['lcoy-recommendations']['extra']['flarum-extension']['category'] = 'forum-widget';
            }
        }, 90),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\Routes('api'))
        ->get('/lcoy-recommendations', 'lcoy-recommendations.list', ListRecommendationsController::class),

    // 讨论变更时主动失效全部缓存（通过 increment 版本号实现）
    (new Extend\Event())
        ->listen(\Flarum\Discussion\Event\Started::class, function () {
            resolve(ListRecommendationsController::class)->invalidateCache();
        })
        ->listen(\Flarum\Discussion\Event\Deleted::class, function () {
            resolve(ListRecommendationsController::class)->invalidateCache();
        })
        ->listen(\Flarum\Discussion\Event\Renamed::class, function () {
            resolve(ListRecommendationsController::class)->invalidateCache();
        })
        ->listen(\Flarum\Discussion\Event\Hidden::class, function () {
            resolve(ListRecommendationsController::class)->invalidateCache();
        })
        ->listen(\Flarum\Discussion\Event\Restored::class, function () {
            resolve(ListRecommendationsController::class)->invalidateCache();
        }),

    (new Extend\Settings())
        ->serializeToForum('lcoy-recommendations.cacheTtl', 'lcoy-recommendations.cache_ttl', 'intval')
        ->default('lcoy-recommendations.recommend_count', 5)
        ->default('lcoy-recommendations.recommend_gravity', 1.5)
        ->default('lcoy-recommendations.latest_count', 5)
        ->default('lcoy-recommendations.latest_days', 7)
        ->default('lcoy-recommendations.latest_max_participants', 5)
        ->default('lcoy-recommendations.most_viewed_count', 5)
        ->default('lcoy-recommendations.most_viewed_min_views', 0)
        ->default('lcoy-recommendations.cache_ttl', 15),
];
