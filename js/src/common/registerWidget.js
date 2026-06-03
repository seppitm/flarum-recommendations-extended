import Widgets from 'ext:fof/forum-widgets-core/common/extend/Widgets';

export default function (app, widgetComponent) {
  new Widgets()
    .add({
      key: 'lcoyRecommendations',
      component: widgetComponent,
      isDisabled: false,
      isUnique: true,
      placement: 'end',
      position: 1,
    })
    .extend(app, 'lcoy-recommendations');
}
