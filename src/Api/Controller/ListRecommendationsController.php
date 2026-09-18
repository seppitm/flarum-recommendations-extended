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

namespace Lcoy\Recommendations\Api\Controller;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Collection;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Lcoy\Recommendations\Service\HotnessCalculator;

class ListRecommendationsController implements RequestHandlerInterface
{
    private const CANDIDATE_POOL     = 80;
    private const CANDIDATE_MAX_DAYS = 60;
    private const RANDOM_POOL_FACTOR = 3;

    private const CACHE_KEY_RECOMMENDED = 'lcoy-recommendations:recommended';
    public const CACHE_KEY_LATEST       = 'lcoy-recommendations:latest';
    private const CACHE_KEY_MOST_VIEWED = 'lcoy-recommendations:most_viewed';

    private const CACHE_KEY_MAP = [
        'recommended' => self::CACHE_KEY_RECOMMENDED,
        'latest'      => self::CACHE_KEY_LATEST,
        'mostViewed'  => self::CACHE_KEY_MOST_VIEWED,
    ];

    private const DEFAULTS = [
        'recommend_count'         => 5,
        'recommend_gravity'       => 1.5,
        'latest_count'            => 5,
        'most_viewed_count'       => 5,
        'most_viewed_min_views'   => 0,
        'cache_ttl'               => 15,
    ];

    private const SELECT_COLUMNS = [
        'id', 'title', 'slug', 'comment_count', 'participant_count',
        'view_count', 'created_at', 'user_id',
    ];

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected CacheRepository $cache,
    ) {
    }

    // ============================================================
    //  请求处理
    // ============================================================

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cfg = $this->loadConfig();
        $ttl = $cfg['cache_ttl'] > 0 ? $cfg['cache_ttl'] * 60 : 0;

        // 1. 批量读取缓存；缓存关闭（ttl=0）时视为全部未命中，绝不返回陈旧数据
        $result = $ttl > 0 ? $this->batchGetCache() : ['recommended' => null, 'latest' => null, 'mostViewed' => null];

        // 全部命中 → 零 DB 查询直接返回
        if ($result['recommended'] !== null && $result['latest'] !== null && $result['mostViewed'] !== null) {
            return new JsonResponse($result);
        }

        // 2. 公开帖子基础查询（不区分用户组，所有用户看到相同内容）
        $base = $this->publicQuery();

        // 3. 仅构建未命中的栏目
        $collections = [];
        if ($result['recommended'] === null) {
            $collections['recommended'] = $this->buildRecommended($base, $cfg['recommend_count'], $cfg['recommend_gravity']);
        }
        if ($result['latest'] === null) {
            $collections['latest'] = $this->buildLatest($base, $cfg['latest_count']);
        }
        if ($result['mostViewed'] === null) {
            $collections['mostViewed'] = $this->buildMostViewed($base, $cfg['most_viewed_count'], $cfg['most_viewed_min_views']);
        }

        // 4. 批量加载用户
        if (!empty($collections)) {
            $this->eagerLoadUsersForAll(...array_values($collections));
        }

        // 5. 序列化 + 写缓存（ttl=0 时不写）
        foreach ($collections as $key => $collection) {
            $serialized = $this->serializeList($collection);
            $result[$key] = $serialized;
            if ($ttl > 0) {
                $this->cache->put(self::CACHE_KEY_MAP[$key], $serialized, $ttl);
            }
        }

        return new JsonResponse($result);
    }

    // ============================================================
    //  缓存读写（走 Flarum 统一 cache.store，由 fof/redis 驱动）
    // ============================================================

    private function batchGetCache(): array
    {
        try {
            // 一次 MGET 批量读取三个键，减少 Redis 网络往返
            $values = $this->cache->getMultiple([
                self::CACHE_KEY_RECOMMENDED,
                self::CACHE_KEY_LATEST,
                self::CACHE_KEY_MOST_VIEWED,
            ]);

            return [
                'recommended' => $values[self::CACHE_KEY_RECOMMENDED] ?? null,
                'latest'      => $values[self::CACHE_KEY_LATEST] ?? null,
                'mostViewed'  => $values[self::CACHE_KEY_MOST_VIEWED] ?? null,
            ];
        } catch (\Throwable $e) {
            return ['recommended' => null, 'latest' => null, 'mostViewed' => null];
        }
    }

    /**
     * 供 extend.php 事件监听器调用：清除指定缓存键。
     */
    public static function cacheForget(string $key): void
    {
        try {
            resolve(CacheRepository::class)->forget($key);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 清除全部三个栏目缓存（帖子被隐藏/删除/恢复时调用，
     * 确保已隐藏的帖子不再出现在任何栏目）。
     */
    public static function invalidateAll(): void
    {
        foreach (self::CACHE_KEY_MAP as $key) {
            self::cacheForget($key);
        }
    }

    /**
     * 供 extend.php content 回调使用：仅从缓存读取，绝不触发构建。
     * 三个键全部命中才注入 payload，否则返回 null 让前端 XHR 兜底。
     */
    public function getFromCache(): ?array
    {
        $cfg = $this->loadConfig();

        if ($cfg['cache_ttl'] === 0) {
            return null;
        }

        $result = $this->batchGetCache();

        if ($result['recommended'] === null || $result['latest'] === null || $result['mostViewed'] === null) {
            return null;
        }

        return $result;
    }

    // ============================================================
    //  公开帖子基础查询（不区分用户组）
    // ============================================================

    private function publicQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Discussion::query()
            ->whereNull('hidden_at')
            ->where('is_private', false)
            ->where('comment_count', '>', 0);
    }

    // ============================================================
    //  设置：一次读取 + 显式数值转型
    // ============================================================

    private function loadConfig(): array
    {
        $cfg = [];

        foreach (self::DEFAULTS as $key => $default) {
            $value = $this->settings->get('lcoy-recommendations.' . $key, (string) $default);
            $cfg[$key] = is_float($default)
                ? max(0.0, (float) $value)
                : max(0, (int) $value);
        }

        return $cfg;
    }

    // ============================================================
    //  批量用户预加载
    // ============================================================

    private function eagerLoadUsersForAll(Collection ...$lists): void
    {
        $allUserIds = [];

        foreach ($lists as $list) {
            foreach ($list->pluck('user_id') as $id) {
                if ($id) {
                    $allUserIds[$id] = true;
                }
            }
        }

        if (empty($allUserIds)) {
            return;
        }

        $users = User::query()
            ->whereIn('id', array_keys($allUserIds))
            // 序列化仅用这三个字段，避免取出全部列
            ->select(['id', 'display_name', 'avatar_url'])
            ->get()
            ->keyBy('id');

        foreach ($lists as $list) {
            foreach ($list as $d) {
                $d->setRelation('user', $users->get($d->user_id));
            }
        }
    }

    // ============================================================
    //  推荐栏目：热度排序 + 随机 Top-N
    // ============================================================

    private function buildRecommended($base, int $limit, float $gravity): Collection
    {
        if ($limit <= 0) {
            return new Collection();
        }

        $candidates = (clone $base)
            ->where('created_at', '>=', Carbon::now()->subDays(self::CANDIDATE_MAX_DAYS))
            ->select(self::SELECT_COLUMNS)
            ->orderBy('created_at', 'desc')
            ->limit(self::CANDIDATE_POOL)
            ->get();

        $ranked   = HotnessCalculator::rank($candidates, $gravity);
        $topIds   = array_keys($ranked);
        $poolSize = min(count($topIds), $limit * self::RANDOM_POOL_FACTOR);
        $poolIds  = array_slice($topIds, 0, $poolSize);

        shuffle($poolIds);

        if (empty($poolIds)) {
            return new Collection();
        }

        $pickedIds = array_slice($poolIds, 0, $limit);
        $positions = array_flip($pickedIds);

        return $candidates->filter(fn ($d) => isset($positions[$d->id]))
            ->sortBy(fn ($d) => $positions[$d->id])
            ->values();
    }

    // ============================================================
    //  最新栏目：纯粹按发布时间降序
    // ============================================================

    private function buildLatest($base, int $limit): Collection
    {
        if ($limit <= 0) {
            return new Collection();
        }

        return (clone $base)
            ->select(self::SELECT_COLUMNS)
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }

    // ============================================================
    //  热门栏目：浏览量门槛 + 随机选取
    // ============================================================

    private function buildMostViewed($base, int $limit, int $minViews): Collection
    {
        if ($limit <= 0) {
            return new Collection();
        }

        $query = (clone $base)
            ->select(self::SELECT_COLUMNS)
            ->orderBy('view_count', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit($limit * self::RANDOM_POOL_FACTOR);

        if ($minViews > 0) {
            $query->where('view_count', '>=', $minViews);
        }

        $candidates = $query->get();

        if ($candidates->isEmpty()) {
            return $candidates;
        }

        return $candidates->shuffle()->take($limit)->values();
    }

    // ============================================================
    //  序列化
    // ============================================================

    private function serializeItem($discussion): array
    {
        $user = ($discussion->relationLoaded('user') && $discussion->user) ? $discussion->user : null;

        return [
            'id'           => $discussion->id,
            'title'        => $discussion->title,
            'slug'         => $discussion->slug,
            'createdAt'    => $discussion->created_at instanceof Carbon
                ? $discussion->created_at->toW3cString()
                : (string) $discussion->created_at,
            'commentCount' => (int) $discussion->comment_count,
            'viewCount'    => (int) ($discussion->view_count ?? 0),
            'user' => $user ? [
                'id'          => $user->id,
                'displayName' => $user->display_name,
                'avatarUrl'   => $user->avatar_url,
            ] : null,
        ];
    }

    private function serializeList($discussions): array
    {
        return array_map(fn ($d) => $this->serializeItem($d), $discussions->all());
    }
}
