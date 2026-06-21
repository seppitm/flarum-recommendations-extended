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

use Flarum\Discussion\Event\Started;
use Flarum\Extend;
use Lcoy\Recommendations\Api\Controller\ListRecommendationsController;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->content(function (\Flarum\Frontend\Document $document, \Psr\Http\Message\ServerRequestInterface $request) {
            // 仅在首页注入 payload（Flarum 2.x 首页路由名为 'default'）
            $routeName = $request->getAttribute('routeName');
            if ($routeName === 'default') {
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
        ->js(__DIR__.'/js/dist/admin.js')
        ->content(function (\Flarum\Frontend\Document $document) {
            if (isset($document->payload['extensions']['lcoy-recommendations']['extra']['flarum-extension']['category'])) {
                $document->payload['extensions']['lcoy-recommendations']['extra']['flarum-extension']['category'] = 'forum-widget';
            }
        }, 90),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\Routes('api'))
        ->get('/lcoy-recommendations', 'lcoy-recommendations.list', ListRecommendationsController::class),

    (new Extend\Settings())
        ->default('lcoy-recommendations.recommend_count', 5)
        ->default('lcoy-recommendations.recommend_gravity', 1.5)
        ->default('lcoy-recommendations.latest_count', 5)
        ->default('lcoy-recommendations.latest_max_participants', 5)
        ->default('lcoy-recommendations.most_viewed_count', 5)
        ->default('lcoy-recommendations.most_viewed_min_views', 0)
        ->default('lcoy-recommendations.cache_ttl', 15),

    // 新帖发布时立即清除最新栏目缓存，保证"有人发帖就更新"
    (new Extend\Event())
        ->listen(Started::class, function () {
            ListRecommendationsController::cacheForget(
                ListRecommendationsController::CACHE_KEY_LATEST
            );
        }),
];
