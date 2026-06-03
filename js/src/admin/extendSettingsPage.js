import Extenders from 'flarum/common/extenders';
import app from 'flarum/admin/app';

const SETTINGS = [
  ['recommend_count', 'recommend_count_label', 'recommend_count_help', '5'],
  ['recommend_gravity', 'recommend_gravity_label', 'recommend_gravity_help', '1.5'],
  ['latest_count', 'latest_count_label', 'latest_count_help', '5'],
  ['latest_days', 'latest_days_label', 'latest_days_help', '7'],
  ['latest_max_participants', 'latest_max_participants_label', 'latest_max_participants_help', '5'],
  ['most_viewed_count', 'most_viewed_count_label', 'most_viewed_count_help', '5'],
  ['most_viewed_min_views', 'most_viewed_min_views_label', 'most_viewed_min_views_help', '0'],
  ['cache_ttl', 'cache_ttl_label', 'cache_ttl_help', '15'],
];

const extender = new Extenders.Admin();

SETTINGS.forEach(([key, label, help, placeholder]) => {
  extender.setting(() => ({
    setting: `lcoy-recommendations.${key}`,
    type: 'number',
    label: app.translator.trans(`lcoy-recommendations.admin.settings.${label}`),
    help: app.translator.trans(`lcoy-recommendations.admin.settings.${help}`),
    placeholder,
  }));
});

export default [extender];
