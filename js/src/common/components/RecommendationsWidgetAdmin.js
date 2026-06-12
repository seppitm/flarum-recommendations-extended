import app from 'flarum/common/app';
import Widget from 'ext:fof/forum-widgets-core/common/components/Widget';

/**
 * Admin 端使用的简化 Widget 组件，仅提供元数据（className, icon, title），
 * 不包含数据加载和渲染逻辑（因为 admin 端没有 DiscussionListItem 等 forum 组件）。
 */
export default class RecommendationsWidgetAdmin extends Widget {
  className() {
    return 'RecommendationsWidget';
  }

  icon() {
    return 'fas fa-star';
  }

  title() {
    return app.translator.trans('lcoy-recommendations.forum.widget.title');
  }

  content() {
    return null;
  }
}
