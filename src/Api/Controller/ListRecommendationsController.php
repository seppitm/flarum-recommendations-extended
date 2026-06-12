<?php

namespace Lcoy\Recommendations\Api\Controller;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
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
    public const CACHE_KEY_LATEST      = 'lcoy-recommendations:latest';
    private const CACHE_KEY_MOST_VIEWED = 'lcoy-recommendations:most_viewed';

    private const DEFAULTS = [
        'recommend_count'         => 5,
        'recommend_gravity'       => 1.5,
        'latest_count'            => 5,
        'latest_max_participants' => 5,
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
        $actor = RequestUtil::getActor($request);
        $cfg   = $this->loadConfig();
        $ttl   = $cfg['cache_ttl'] > 0 ? $cfg['cache_ttl'] * 60 : 0;

        if ($ttl === 0) {
            return new JsonResponse($this->buildAllData($actor, $cfg));
        }

        $recommended = $this->cache->remember(self::CACHE_KEY_RECOMMENDED, $ttl, fn () => $this->buildRecommendedColumn($actor, $cfg));
        $latest      = $this->cache->remember(self::CACHE_KEY_LATEST, $ttl, fn () => $this->buildLatestColumn($actor, $cfg));
        $mostViewed  = $this->cache->remember(self::CACHE_KEY_MOST_VIEWED, $ttl, fn () => $this->buildMostViewedColumn($actor, $cfg));

        return new JsonResponse([
            'recommended' => $recommended,
            'latest'      => $latest,
            'mostViewed'  => $mostViewed,
        ]);
    }

    /**
     * 供 extend.php content 回调使用：仅从缓存读取，绝不触发构建。
     * 三个键全部命中才注入 payload，否则返回 null 让前端 XHR 兜底。
     *
     * 优先使用 store->many()（一次 Redis MGET），若驱动不支持则回退到
     * 逐条 get()，保证在文件缓存等非 Redis 环境下也正常工作。
     */
    public function getFromCache(ServerRequestInterface $request): ?array
    {
        $cfg = $this->loadConfig();

        if ($cfg['cache_ttl'] === 0) {
            return null;
        }

        try {
            $store = $this->cache->getStore();

            // Redis / Memcached / DynamoDB 支持批量读取 → 1 次网络往返
            if (method_exists($store, 'many')) {
                $values      = $store->many([self::CACHE_KEY_RECOMMENDED, self::CACHE_KEY_LATEST, self::CACHE_KEY_MOST_VIEWED]);
                $recommended = $values[self::CACHE_KEY_RECOMMENDED] ?? null;
                $latest      = $values[self::CACHE_KEY_LATEST] ?? null;
                $mostViewed  = $values[self::CACHE_KEY_MOST_VIEWED] ?? null;
            } else {
                $recommended = $this->cache->get(self::CACHE_KEY_RECOMMENDED);
                $latest      = $this->cache->get(self::CACHE_KEY_LATEST);
                $mostViewed  = $this->cache->get(self::CACHE_KEY_MOST_VIEWED);
            }

            if ($recommended === null || $latest === null || $mostViewed === null) {
                return null;
            }

            return [
                'recommended' => $recommended,
                'latest'      => $latest,
                'mostViewed'  => $mostViewed,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ============================================================
    //  全量构建（ttl=0 时使用，共用 whereVisibleTo + 用户查询）
    // ============================================================

    private function buildAllData($actor, array $cfg): array
    {
        $base = Discussion::query()->whereVisibleTo($actor);

        $recommended = $this->buildRecommended($base, $cfg['recommend_count'], $cfg['recommend_gravity']);
        $latest      = $this->buildLatest($base, $cfg['latest_count'], $cfg['latest_max_participants']);
        $mostViewed  = $this->buildMostViewed($base, $cfg['most_viewed_count'], $cfg['most_viewed_min_views']);

        $this->eagerLoadUsersForAll($recommended, $latest, $mostViewed);

        return [
            'recommended' => $this->serializeList($recommended),
            'latest'      => $this->serializeList($latest),
            'mostViewed'  => $this->serializeList($mostViewed),
        ];
    }

    // ============================================================
    //  单栏目构建（缓存未命中时按需构建）
    // ============================================================

    private function buildRecommendedColumn($actor, array $cfg): array
    {
        $base        = Discussion::query()->whereVisibleTo($actor);
        $discussions = $this->buildRecommended($base, $cfg['recommend_count'], $cfg['recommend_gravity']);
        $this->eagerLoadUsersForAll($discussions);

        return $this->serializeList($discussions);
    }

    private function buildLatestColumn($actor, array $cfg): array
    {
        $base        = Discussion::query()->whereVisibleTo($actor);
        $discussions = $this->buildLatest($base, $cfg['latest_count'], $cfg['latest_max_participants']);
        $this->eagerLoadUsersForAll($discussions);

        return $this->serializeList($discussions);
    }

    private function buildMostViewedColumn($actor, array $cfg): array
    {
        $base        = Discussion::query()->whereVisibleTo($actor);
        $discussions = $this->buildMostViewed($base, $cfg['most_viewed_count'], $cfg['most_viewed_min_views']);
        $this->eagerLoadUsersForAll($discussions);

        return $this->serializeList($discussions);
    }

    // ============================================================
    //  设置：一次读取 + 显式数值转型 + static 缓存
    // ============================================================

    private function loadConfig(): array
    {
        static $cfg = null;

        if ($cfg !== null) {
            return $cfg;
        }

        foreach (self::DEFAULTS as $key => $default) {
            $value = $this->settings->get('lcoy-recommendations.' . $key, (string) $default);
            $cfg[$key] = match ($key) {
                'recommend_gravity' => max(0.0, (float) $value),
                'cache_ttl'         => max(0, (int) $value),
                default             => max(0, (int) $value),
            };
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
        // 边界保护：防止后台误设为 0 或负数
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
        $poolSize = min(count($topIds), max($limit, $limit * self::RANDOM_POOL_FACTOR));
        $poolIds  = array_slice($topIds, 0, $poolSize);

        shuffle($poolIds);

        if (empty($poolIds)) {
            return new Collection();
        }

        $pickedIds = array_slice($poolIds, 0, $limit);
        $positions = array_flip($pickedIds);

        return $candidates->filter(fn ($d) => in_array($d->id, $pickedIds, true))
            ->sortBy(fn ($d) => $positions[$d->id])
            ->values();
    }

    // ============================================================
    //  最新栏目：低参与度帖子，按发布时间降序
    // ============================================================

    private function buildLatest($base, int $limit, int $maxParticipants): Collection
    {
        if ($limit <= 0) {
            return new Collection();
        }

        return (clone $base)
            ->where('participant_count', '<=', $maxParticipants)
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

        $poolSize = max($limit, $limit * self::RANDOM_POOL_FACTOR);

        $query = (clone $base)
            ->select(self::SELECT_COLUMNS)
            ->orderBy('view_count', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit($poolSize);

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
            'id'               => $discussion->id,
            'title'            => $discussion->title,
            'slug'             => $discussion->slug,
            'createdAt'        => $discussion->created_at instanceof Carbon
                ? $discussion->created_at->toW3cString()
                : (string) $discussion->created_at,
            'commentCount'     => (int) $discussion->comment_count,
            'participantCount' => (int) $discussion->participant_count,
            'viewCount'        => (int) ($discussion->view_count ?? 0),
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
