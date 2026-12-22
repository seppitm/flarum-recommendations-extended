<?php

use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $settings = $schema->getConnection()->table('settings');
        $legacy = (clone $settings)->where('key', 'justoverclock-hot-discussions.discLimit')->value('value');

        if ($legacy !== null && ctype_digit((string) $legacy) && (int) $legacy > 0) {
            (clone $settings)->insertOrIgnore([
                'key' => 'lcoy-recommendations.hot_count',
                'value' => (string) (int) $legacy,
            ]);
        }
    },
    'down' => function (Builder $schema): void {
        // Keep the copied setting, which may have been changed after migration.
    },
];
