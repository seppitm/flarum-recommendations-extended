import Extenders from 'flarum/common/extenders';
import app from 'flarum/admin/app';

// [key, label键, help键, placeholder, 输入约束]
// min/step 会透传到 <input type="number">（FormGroup 原样展开额外属性）
const SETTINGS = [
  ['hot_count', 'hot_count_label', 'hot_count_help', '10', { min: 0 }],
  ['latest_count', 'latest_count_label', 'latest_count_help', '5', { min: 0 }],
  ['most_viewed_count', 'most_viewed_count_label', 'most_viewed_count_help', '5', { min: 0 }],
  ['most_viewed_min_views', 'most_viewed_min_views_label', 'most_viewed_min_views_help', '0', { min: 0 }],
  ['cache_ttl', 'cache_ttl_label', 'cache_ttl_help', '15', { min: 0 }],
  ['recommend_ttl', 'hot_ttl_label', 'hot_ttl_help', '0', { min: 0 }],
  ['latest_ttl', 'latest_ttl_label', 'latest_ttl_help', '0', { min: 0 }],
  ['most_viewed_ttl', 'most_viewed_ttl_label', 'most_viewed_ttl_help', '0', { min: 0 }],
];

const extender = new Extenders.Admin();

SETTINGS.forEach(([key, label, help, placeholder, inputAttrs]) => {
  extender.setting(() => ({
    setting: `lcoy-recommendations.${key}`,
    type: 'number',
    label: app.translator.trans(`lcoy-recommendations.admin.settings.${label}`),
    help: app.translator.trans(`lcoy-recommendations.admin.settings.${help}`),
    placeholder,
    ...inputAttrs,
  }));
});

export default [extender];
