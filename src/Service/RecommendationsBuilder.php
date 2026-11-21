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

namespace Lcoy\Recommendations\Service;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Flarum\User\User;
// 依赖具体类而非 Contracts 接口：批量读用的 getMultiple()（MGET）未在接口中声明。
// Flarum 已把 'cache.store' 同时别名到该具体类，容器解析结果与契约一致。
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Collection;

/**
 * 三栏推荐列表的唯一构建入口：缓存键、TTL、构建与序列化都在这里，
 * 控制器（同步兜底）与队列任务（异步预热）共用同一份实现。
 */
class RecommendationsBuilder
{
    /** 键名带版本号：升级导致数据结构变化时，旧键不会被误读，也无需人工清缓存 */
    public const KEY_PREFIX = 'lcoy-recommendations:v2:';

    /** 三栏键名（不含前缀）=> 该栏的独立 TTL 设置键（0 表示跟随基础缓存时长） */
    private const COLUMNS = [
        'recommended' => 'recommend_ttl',
        'latest'      => 'latest_ttl',
        'mostViewed'  => 'most_viewed_ttl',
    ];

    private const CANDIDATE_POOL     = 80;
    private const RANDOM_POOL_FACTOR = 3;
    private const VIEW_COUNT_COLUMN  = 'view_count';
    private const SCHEMA_CACHE_KEY   = self::KEY_PREFIX.'has_view_count';
    private const SCHEMA_CACHE_TTL   = 3600;

    private const DEFAULTS = [
        'recommend_count'       => 5,
        'recommend_gravity'     => 1.5,
        'latest_count'          => 5,
        'most_viewed_count'     => 5,
        'most_viewed_min_views' => 0,
        'cache_ttl'             => 15,
        'recommend_ttl'         => 0,
        'latest_ttl'            => 0,
        'most_viewed_ttl'       => 0,
        'candidate_max_days'    => 60,
    ];

    private const SELECT_COLUMNS = [
        'id', 'title', 'slug', 'comment_count', 'participant_count',
        'created_at', 'user_id',
    ];

    private ?bool $hasViewCount = null;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected CacheRepository $cache,
        protected ConnectionInterface $db,
    ) {
    }

    // ============================================================
    //  对外入口
    // ============================================================

    /**
     * 读缓存 + 只构建缺失的栏目 + 写回。缓存关闭时全部实时构建、不写。
     */
    public function all(): array
    {
        $cfg          = $this->config();
        $cacheEnabled = $cfg['cache_ttl'] > 0;
        $cached       = $cacheEnabled ? $this->readAll() : [];

        $lists = [];
        $built = [];

        foreach (array_keys(self::COLUMNS) as $column) {
            if (isset($cached[$column])) {
                $lists[$column] = $cached[$column];
            } else {
                $built[$column] = $this->build($column, $cfg);
            }
        }

        if ($built !== []) {
            $toCache = $this->serializeAll($built);
            $lists   = array_merge($lists, $toCache);

            if ($cacheEnabled) {
                $this->writeAll($toCache, $cfg);
            }
        }

        return $this->ordered($lists);
    }

    /**
     * 仅供页面 payload 注入：三栏全部命中才返回，否则交给前端 XHR 兜底。
     * 绝不触发构建，保证首页渲染零数据库查询。
     */
    public function payload(): ?array
    {
        $cfg = $this->config();

        if ($cfg['cache_ttl'] <= 0) {
            return null;
        }

        $lists = $this->readAll();

        foreach (array_keys(self::COLUMNS) as $column) {
            if (! isset($lists[$column])) {
                return null;
            }
        }

        return $this->ordered($lists);
    }

    /**
     * 补齐指定栏目（null = 全部）的缓存。默认只重建缺失的键：
     * 事件路径会先 forget，定时预热则只补已过期的栏目——
     * 这样栏目 TTL 始终是新鲜度的权威，而不是被预热周期悄悄覆盖。
     *
     * @param string[]|null $columns
     * @param bool          $force 已有键也强制重建
     */
    public function warm(?array $columns = null, bool $force = false): void
    {
        $cfg = $this->config();

        if ($cfg['cache_ttl'] <= 0) {
            // 缓存已关闭：预热没有意义，也不该在后台产生查询
            return;
        }

        $columns ??= array_keys(self::COLUMNS);

        if (! $force) {
            $existing = $this->readAll();

            $columns = array_values(array_filter(
                $columns,
                fn (string $column) => isset(self::COLUMNS[$column]) && ! isset($existing[$column])
            ));
        }

        $lists = [];

        foreach ($columns as $column) {
            if (isset(self::COLUMNS[$column])) {
                $lists[$column] = $this->build($column, $cfg);
            }
        }

        if ($lists !== []) {
            $this->writeAll($this->serializeAll($lists), $cfg);
        }
    }

    /**
     * 清除缓存键。$columns 为 null 时清除三栏。
     *
     * @param string[]|null $columns
     */
    public static function forget(?array $columns = null): void
    {
        $columns ??= array_keys(self::COLUMNS);

        try {
            $cache = resolve(CacheRepository::class);

            foreach ($columns as $column) {
                $cache->forget(self::KEY_PREFIX.$column);
            }
        } catch (\Throwable) {
            // 缓存不可用时无需失效：下一次读取本来就落到实时构建
        }
    }

    // ============================================================
    //  TTL
    // ============================================================

    /**
     * 栏目 TTL（秒）。栏目设置 0 = 跟随基础缓存时长；基础时长为 0 则整体关闭缓存。
     *
     * TTL 只在写入时生效，因此改设置不会让已有键立刻过期——
     * 由 extend.php 的 Settings\Saved 监听统一清键并重新预热。
     */
    public static function ttlFor(string $column, array $cfg): int
    {
        $base = (int) ($cfg['cache_ttl'] ?? 0);

        if ($base <= 0) {
            return 0;
        }

        $own = (int) ($cfg[self::COLUMNS[$column] ?? ''] ?? 0);

        return ($own > 0 ? $own : $base) * 60;
    }

    // ============================================================
    //  设置
    // ============================================================

    public function config(): array
    {
        $cfg = [];

        foreach (self::DEFAULTS as $key => $default) {
            $value = $this->settings->get('lcoy-recommendations.'.$key, (string) $default);

            $cfg[$key] = is_float($default)
                ? max(0.0, (float) $value)
                : max(0, (int) $value);
        }

        return $cfg;
    }

    // ============================================================
    //  缓存读写
    // ============================================================

    private function readAll(): array
    {
        $keys = array_map(fn (string $column) => self::KEY_PREFIX.$column, array_keys(self::COLUMNS));

        try {
            // 一次 MGET 批量读取三栏，减少 Redis 往返
            $values = $this->cache->getMultiple($keys);
        } catch (\Throwable) {
            // Redis/文件缓存不可用 → 全部视为未命中，走实时构建，绝不让页面白屏
            return [];
        }

        if (! is_array($values)) {
            $values = iterator_to_array($values);
        }

        $lists = [];

        foreach (array_keys(self::COLUMNS) as $column) {
            $value = $values[self::KEY_PREFIX.$column] ?? null;

            if (is_array($value)) {
                $lists[$column] = $value;
            }
        }

        return $lists;
    }

    /**
     * MSET 无法逐键设 TTL：三栏 TTL 相同时合并为一次写入（默认配置即如此），
     * 不一致时才逐键写入。
     */
    private function writeAll(array $lists, array $cfg): void
    {
        $entries = [];
        $ttls    = [];

        foreach ($lists as $column => $items) {
            $ttl = self::ttlFor($column, $cfg);

            if ($ttl > 0) {
                $entries[self::KEY_PREFIX.$column] = $items;
                $ttls[]                            = $ttl;
            }
        }

        if ($entries === []) {
            return;
        }

        try {
            if (count(array_unique($ttls)) === 1) {
                $this->cache->putMany($entries, $ttls[0]);
            } else {
                $index = 0;

                foreach ($entries as $key => $items) {
                    $this->cache->put($key, $items, $ttls[$index++]);
                }
            }
        } catch (\Throwable) {
            // 写缓存失败只影响下一次读，不影响本次响应
        }
    }

    // ============================================================
    //  构建
    // ============================================================

    private function build(string $column, array $cfg): Collection
    {
        return match ($column) {
            'recommended' => $this->buildRecommended($cfg),
            'latest'      => $this->buildLatest($cfg),
            'mostViewed'  => $this->buildMostViewed($cfg),
            default       => new Collection(),
        };
    }

    /**
     * 三个栏目对所有用户共享同一份缓存，因此必须按最严格的可见性构建：
     * 使用访客身份应用 whereVisibleTo()，从而复用 Flarum 及各扩展注册的
     * 全部可见性作用域（核心的私密/隐藏/零回复，以及 flarum/tags 的受限标签）。
     * 若自行拼 where 条件会绕过这些作用域，导致受限标签内的帖子泄露给访客。
     */
    private function publicQuery(): EloquentBuilder
    {
        return Discussion::query()->whereVisibleTo(new Guest());
    }

    private function selectColumns(): array
    {
        return $this->hasViewCount()
            ? [...self::SELECT_COLUMNS, self::VIEW_COUNT_COLUMN]
            : self::SELECT_COLUMNS;
    }

    private function buildRecommended(array $cfg): Collection
    {
        $limit = $cfg['recommend_count'];

        if ($limit <= 0) {
            return new Collection();
        }

        $candidates = $this->publicQuery()
            ->where('created_at', '>=', Carbon::now()->subDays(max(1, $cfg['candidate_max_days'])))
            ->select($this->selectColumns())
            ->orderBy('created_at', 'desc')
            ->limit(self::CANDIDATE_POOL)
            ->get();

        $ranked   = HotnessCalculator::rank($candidates, $cfg['recommend_gravity']);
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

    private function buildLatest(array $cfg): Collection
    {
        $limit = $cfg['latest_count'];

        if ($limit <= 0) {
            return new Collection();
        }

        return $this->publicQuery()
            ->select($this->selectColumns())
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }

    private function buildMostViewed(array $cfg): Collection
    {
        $limit    = $cfg['most_viewed_count'];
        $minViews = $cfg['most_viewed_min_views'];

        if ($limit <= 0) {
            return new Collection();
        }

        $query = $this->publicQuery()->select($this->selectColumns());

        // 无 view_count 列时退化为按发布时间排序（该栏目此时与"最新"重合）
        if ($this->hasViewCount()) {
            $query->orderBy(self::VIEW_COUNT_COLUMN, 'desc');

            if ($minViews > 0) {
                $query->where(self::VIEW_COUNT_COLUMN, '>=', $minViews);
            }
        }

        $candidates = $query->orderBy('created_at', 'desc')
            ->limit($limit * self::RANDOM_POOL_FACTOR)
            ->get();

        if ($candidates->isEmpty()) {
            return $candidates;
        }

        return $candidates->shuffle()->take($limit)->values();
    }

    // ============================================================
    //  view_count 列探测（fof/discussion-views 为可选依赖）
    // ============================================================

    /**
     * discussions.view_count 由 fof/discussion-views 迁移创建，不是核心列。
     * 未安装时若直接查询该列会抛"未知列"错误，导致三个栏目全部失败。
     *
     * 探测本身要走 information_schema（实测约 4ms），故结果缓存 1 小时：
     * 既能省掉每次冷构建的开销，扩展装卸后也会自行纠正，无需额外事件。
     */
    private function hasViewCount(): bool
    {
        if ($this->hasViewCount !== null) {
            return $this->hasViewCount;
        }

        try {
            $this->hasViewCount = (bool) $this->cache->remember(
                self::SCHEMA_CACHE_KEY,
                self::SCHEMA_CACHE_TTL,
                fn () => $this->probeViewCount()
            );
        } catch (\Throwable) {
            $this->hasViewCount = $this->probeViewCount();
        }

        return $this->hasViewCount;
    }

    private function probeViewCount(): bool
    {
        return $this->db->getSchemaBuilder()->hasColumn('discussions', self::VIEW_COUNT_COLUMN);
    }

    // ============================================================
    //  序列化
    // ============================================================

    /**
     * @param array<string, Collection> $lists
     *
     * @return array<string, array>
     */
    private function serializeAll(array $lists): array
    {
        $this->eagerLoadUsers(...array_values($lists));

        $out = [];

        foreach ($lists as $column => $discussions) {
            $out[$column] = array_map(fn ($d) => $this->serializeItem($d), $discussions->all());
        }

        return $out;
    }

    /**
     * N+1 消除：三栏作者合并为一次 whereIn，再回填到各自模型。
     */
    private function eagerLoadUsers(Collection ...$lists): void
    {
        $userIds = [];

        foreach ($lists as $list) {
            foreach ($list->pluck('user_id') as $id) {
                if ($id) {
                    $userIds[$id] = true;
                }
            }
        }

        if ($userIds === []) {
            return;
        }

        // display_name 是 DisplayNameDriver 计算的访问器而非真实列，
        // 不可在 select 中指定；用户行数极少（≤15），直接取全列
        $users = User::query()
            ->whereIn('id', array_keys($userIds))
            ->get()
            ->keyBy('id');

        foreach ($lists as $list) {
            foreach ($list as $discussion) {
                $discussion->setRelation('user', $users->get($discussion->user_id));
            }
        }
    }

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

    /**
     * 固定三栏顺序：前端按这个结构渲染，与 API 响应保持一致。
     *
     * @param array<string, array> $lists
     */
    private function ordered(array $lists): array
    {
        return [
            'recommended' => $lists['recommended'] ?? [],
            'latest'      => $lists['latest'] ?? [],
            'mostViewed'  => $lists['mostViewed'] ?? [],
        ];
    }
}
