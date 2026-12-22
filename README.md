# Recommendations Extended

A compact discussion widget for Flarum 2.1 using [FoF Forum Widgets Core](https://github.com/FriendsOfFlarum/forum-widgets-core). Based on the MIT-licensed [Lcoy Recommendations v1.9.1](https://gitee.com/lcoy/flarum-recommendations/tree/v1.9.1).

## Features

- Hot discussions, latest discussions and most viewed discussions in three vertically stacked sections.
- Hot Discussions uses the original reply-count ordering from [justoverclock/hot-discussions](https://github.com/justoverclockl/hot-discussions) and imports its saved discussion limit when available.
- Clickable discussion titles with wrapping for narrow sidebars, mobile screens and long titles.
- Theme-colored links, compact list markers and native FoF widget panels, including dark mode.
- English and German translations and configurable item counts, view threshold and cache duration.
- Guest-visible discussions only, using the original Flarum visibility scopes. Most Viewed is sorted by view count, with creation date and ID for ties.

## Installation

```sh
composer config repositories.seppitm-recommendations git https://github.com/seppitm/flarum-recommendations-extended.git
composer require lcoy/recommendations:1.9.3
php flarum migrate
php flarum cache:clear
```

The original Composer package name, extension ID, migration and widget registration key are preserved so existing settings and widget placement continue to work. Enable the widget in FoF Forum Widgets Core. Optional `fof/discussion-views` supplies the view-count data used for the Most Viewed ranking.

## Lizenz / License

MIT. Original project and copyright (c) 2026 Lcoy. The upstream commit history and LICENSE file are preserved. Modifications by seppitm.
