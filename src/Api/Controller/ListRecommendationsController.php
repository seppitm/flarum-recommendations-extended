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
    private const CACHE_KEY_PREFIX   = 'lcoy-recommendations:data';

    /**
     * 用于主动失效缓存的版本号。当讨论发生变更时，事件监听器会 increment
     * 该 key，使所有旧 cache key 自然失效，避免遍历删除带来的雪崩。
     */
    private const CACHE_VERSION_KEY  = 'lcoy-recommendations:version';

    private const DEFAULTS = [
        'recommend_count'         => 5,
        'recommend_gravity'       => 1.5,
        'latest_count'            => 5,
        'latest_days'             => 7,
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

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor    = RequestUtil::getActor($request);
        $cacheTtl = max(0, (int) $this->setting('cache_ttl'));

        if ($cacheTtl === 0) {
            $data = $this->buildData($actor);
        } else {
            $cacheKey = $this->buildCacheKey($actor);
            $data     = $this->cache->remember($cacheKey, $cacheTtl * 60, fn () => $this->buildData($actor));
        }

        return new JsonResponse($data);
    }

    /**
     * 根据当前用户生成隔离的缓存 key。
     * 仅用 user_id 分组（groups 极少变动，whereVisibleTo 已做权限过滤），
     * 附加版本号以支持事件驱动的主动失效。
     */
    private function buildCacheKey($actor): string
    {
        $version = (int) $this->cacheVersion();

        if (!$actor || $actor->isGuest()) {
            return self::CACHE_KEY_PREFIX . ':guest:v' . $version;
        }

        return self::CACHE_KEY_PREFIX . ':u:' . $actor->id . ':v' . $version;
    }

    /**
     * 读取缓存版本号（用于 cache key 拼接）。出错时回退 0，
     * 保证即使缓存层暂时不可用，buildCacheKey 也能正常返回稳定 key。
     */
    private function cacheVersion(): int
    {
        try {
            return (int) ($this->cache->get(self::CACHE_VERSION_KEY) ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 供 extend.php content 回调使用：仅从缓存读取，绝不触发构建。
     * 返回 null 表示缓存未命中（或缓存层异常），前端自行降级到 XHR。
     */
    public function getFromCache(ServerRequestInterface $request): ?array
    {
        $actor    = RequestUtil::getActor($request);
        $cacheTtl = max(0, (int) $this->setting('cache_ttl'));

        if ($cacheTtl === 0) {
            return null;
        }

        try {
            return $this->cache->get($this->buildCacheKey($actor));
        } catch (\Throwable $e) {
            // 缓存层（Redis/文件）异常时返回 null，让前端 XHR 兜底，
            // 避免一个扩展的缓存故障导致整站 500。
            return null;
        }
    }

    /**
     * 主动失效全部缓存：仅 increment 版本号，使所有旧 cache key
     * 立刻失配，新请求走 buildData 重建。比逐个 forget 更轻量，
     * 也避免遍历删除触发的雪崩。
     *
     * 注意：依赖缓存驱动的原子 increment（Redis/Memcached 支持）。
     * 文件驱动下 increment 会抛异常——此处静默吞掉，缓存会随 TTL 自然过期。
     */
    public function invalidateCache(): void
    {
        try {
            $this->cache->add(self::CACHE_VERSION_KEY, 0, 60 * 24 * 30);
            $this->cache->increment(self::CACHE_VERSION_KEY);
        } catch (\Throwable $e) {
            // 文件驱动等不支持 increment 的场景下静默失败，
            // 缓存最多保留 cache_ttl 分钟（默认 15）后自然失效。
        }
    }

    // ============================================================
    //  数据构建
    // ============================================================

    private function buildData($actor): array
    {
        $base = Discussion::query()->whereVisibleTo($actor);

        $recommended = $this->buildRecommended($base, (int) $this->setting('recommend_count'), (float) $this->setting('recommend_gravity'));
        $latest      = $this->buildLatest($base, (int) $this->setting('latest_count'), (int) $this->setting('latest_days'), (int) $this->setting('latest_max_participants'));
        $mostViewed  = $this->buildMostViewed($base, (int) $this->setting('most_viewed_count'), (int) $this->setting('most_viewed_min_views'));

        // 合并所有 user_id，一次性批量加载用户（避免 3 次独立 with('user') 重复查询）
        $allUserIds = $recommended->pluck('user_id')
            ->merge($latest->pluck('user_id'))
            ->merge($mostViewed->pluck('user_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $users = !empty($allUserIds)
            ? User::query()->whereIn('id', $allUserIds)->get()->keyBy('id')
            : new Collection();

        foreach ([$recommended, $latest, $mostViewed] as $list) {
            foreach ($list as $d) {
                $d->setRelation('user', $users->get($d->user_id));
            }
        }

        // 直接返回序列化后的数组存入缓存，缓存命中时零开销
        return [
            'recommended' => $this->serializeList($recommended),
            'latest'      => $this->serializeList($latest),
            'mostViewed'  => $this->serializeList($mostViewed),
        ];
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
    //  最新栏目：时间窗口内 + 低参与度，按发布时间降序
    // ============================================================

    private function buildLatest($base, int $limit, int $days, int $maxParticipants): Collection
    {
        return (clone $base)
            ->where('created_at', '>=', Carbon::now()->subDays($days))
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
    //  辅助方法
    // ============================================================

    private function setting(string $key): string
    {
        $fullKey = 'lcoy-recommendations.' . $key;
        return $this->settings->get($fullKey, (string) (self::DEFAULTS[$key] ?? ''));
    }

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
