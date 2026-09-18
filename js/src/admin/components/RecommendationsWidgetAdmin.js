import Widget from 'ext:fof/forum-widgets-core/common/components/Widget';

/**
 * Admin 端使用的占位 Widget：仅提供 className 元数据供小组件管理界面识别，
 * 无数据加载与渲染（admin 端没有 forum 的 Discussion 组件与路由）。
 */
export default class RecommendationsWidgetAdmin extends Widget {
  className() {
    return 'RecommendationsWidget';
  }

  title() {
    return '';
  }

  content() {
    return null;
  }
}
