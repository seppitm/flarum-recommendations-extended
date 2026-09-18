import app from 'flarum/admin/app';
import extendSettings from './src/admin/extendSettingsPage';
import registerWidget from './src/common/registerWidget';
import RecommendationsWidgetAdmin from './src/admin/components/RecommendationsWidgetAdmin';

export { extendSettings as extend };

app.initializers.add('lcoy/recommendations', () => {
  registerWidget(app, RecommendationsWidgetAdmin);
});
