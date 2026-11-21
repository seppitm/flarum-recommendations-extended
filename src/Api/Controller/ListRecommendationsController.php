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

namespace Lcoy\Recommendations\Api\Controller;

use Laminas\Diactoros\Response\JsonResponse;
use Lcoy\Recommendations\Service\RecommendationsBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 只负责协议层：构建、缓存与序列化都在 RecommendationsBuilder 里，
 * 与队列预热共用同一份实现。
 */
class ListRecommendationsController implements RequestHandlerInterface
{
    public function __construct(protected RecommendationsBuilder $builder)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return new JsonResponse($this->builder->all());
        } catch (\Throwable $e) {
            // 数据库/缓存同时不可用的极端情况：返回空三栏，前端显示「暂无帖子」，
            // 而不是把小部件变成 500
            resolve('log')->error('[lcoy/recommendations] 构建失败：'.$e->getMessage());

            return new JsonResponse([
                'recommended' => [],
                'latest'      => [],
                'mostViewed'  => [],
            ]);
        }
    }

    /**
     * 供 extend.php 的 content 回调使用：仅从缓存读取，绝不触发构建。
     * 三栏全部命中才注入 payload，否则返回 null 让前端 XHR 兜底。
     */
    public function getFromCache(): ?array
    {
        return $this->builder->payload();
    }
}
