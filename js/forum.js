import app from 'flarum/forum/app';
import registerWidget from './src/common/registerWidget';
import RecommendationsWidget from './src/forum/components/RecommendationsWidget';

app.initializers.add('lcoy/recommendations', () => {
  registerWidget(app, RecommendationsWidget);
});
