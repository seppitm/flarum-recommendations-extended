<?php

/*
 * This file is part of lcoy/recommendations.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        // view_count 由可选的 fof/discussion-views 提供，未安装时无需索引
        if (! $schema->hasColumn('discussions', 'view_count')) {
            return;
        }

        // 热门栏目按 view_count DESC, created_at DESC 排序；
        // 缺索引时会全表扫描 + filesort。按列数组判断，避免与已有索引重复。
        if ($schema->hasIndex('discussions', ['view_count', 'created_at'])) {
            return;
        }

        $schema->table('discussions', function (Blueprint $table) {
            $table->index(['view_count', 'created_at']);
        });
    },

    'down' => function (Builder $schema) {
        if (! $schema->hasIndex('discussions', ['view_count', 'created_at'])) {
            return;
        }

        $schema->table('discussions', function (Blueprint $table) {
            $table->dropIndex(['view_count', 'created_at']);
        });
    },
];
