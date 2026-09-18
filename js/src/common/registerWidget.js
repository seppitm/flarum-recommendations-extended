import Widgets from 'ext:fof/forum-widgets-core/common/extend/Widgets';

export default function (app, widgetComponent) {
  new Widgets()
    .add({
      key: 'lcoyRecommendations',
      component: widgetComponent,
      isDisabled: false,
      // 被 FoF 后台小组件管理器的 isWidgetAvailable() 读取，不可省略
      isUnique: true,
      placement: 'end',
      position: 1,
    })
    .extend(app, 'lcoy-recommendations');
}
