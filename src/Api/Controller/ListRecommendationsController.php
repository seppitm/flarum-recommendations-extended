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

        // 三个栏目独立缓存：命中则零开销，未命中则按需构建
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
     * 使用 store->many() 将 3 次 Redis GET 合并为 1 次 MGET。
     */
    public function getFromCache(ServerRequestInterface $request): ?array
    {
        $cfg = $this->loadConfig();

        if ($cfg['cache_ttl'] === 0) {
            return null;
        }

        try {
            $keys   = [self::CACHE_KEY_RECOMMENDED, self::CACHE_KEY_LATEST, self::CACHE_KEY_MOST_VIEWED];
            $values = $this->cache->getStore()->many($keys);

            $recommended = $values[self::CACHE_KEY_RECOMMENDED] ?? null;
            $latest      = $values[self::CACHE_KEY_LATEST] ?? null;
            $mostViewed  = $values[self::CACHE_KEY_MOST_VIEWED] ?? null;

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
    //  全量构建（ttl=0 时使用，三个栏目共享一次 whereVisibleTo + 一次用户查询）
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
    //  设置：一次读取全部，减少重复 DB/cache 查询
    // ============================================================

    private function loadConfig(): array
    {
        // Flarum 的 settings repository 已缓存，但 9 次单独 Key 查找仍有开销。
        // 用一个本地 static 变量在单次请求内避免重复读取。
        static $cfg = null;

        if ($cfg !== null) {
            return $cfg;
        }

        $cfg = [];
        foreach (self::DEFAULTS as $key => $default) {
            $cfg[$key] = $this->settings->get(
                'lcoy-recommendations.' . $key,
                (string) $default
            );
        }

        // 数值转型（仅缓存 TTL 在下游用到，其他在 builder 里转型）
        $cfg['cache_ttl'] = max(0, (int) $cfg['cache_ttl']);

        return $cfg;
    }

    // ============================================================
    //  批量用户预加载（合并 1-3 个 Collection 去重后一次查询）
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
    //  新帖发布时通过 Started 事件主动清除缓存，保证即时更新
    // ============================================================

    private function buildLatest($base, int $limit, int $maxParticipants): Collection
    {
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
