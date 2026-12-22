import app from 'flarum/forum/app';
import Widget from 'ext:fof/forum-widgets-core/common/components/Widget';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';

export default class RecommendationsWidget extends Widget {
  oninit(vnode) {
    super.oninit(vnode);
    this.error = false;
    this.refreshing = false;

    const payload = app.data['lcoy-recommendations-data'];
    this.applyData(payload || {});
    this.loading = !payload;
  }

  oncreate(vnode) {
    super.oncreate(vnode);
    if (this.loading) this.refresh();
  }

  applyData(result) {
    this.latest = Array.isArray(result.latest) ? result.latest : [];
    this.mostViewed = Array.isArray(result.mostViewed) ? result.mostViewed : [];
  }

  className() {
    return 'RecommendationsWidget FofWidgets-Widget--flat';
  }

  title() {
    return '';
  }

  refresh() {
    if (this.refreshing) return;
    this.refreshing = true;
    this.loading = true;
    this.error = false;

    app.request({
      method: 'GET',
      url: app.forum.attribute('apiUrl') + '/lcoy-recommendations',
    }).then((result) => {
      this.applyData(result);
    }).catch(() => {
      this.error = true;
    }).finally(() => {
      this.loading = false;
      this.refreshing = false;
      m.redraw();
    });
  }

  renderSection(titleKey, discussions) {
    return (
      <section className="RecommendationsWidget-section">
        <h3 className="FofWidgets-Widget-title RecommendationsWidget-sectionTitle">
          {app.translator.trans(titleKey)}
        </h3>
        <div className="RecommendationsWidget-panel">
          {discussions.length === 0 ? (
            <div className="RecommendationsWidget-empty">{app.translator.trans('lcoy-recommendations.forum.widget.empty')}</div>
          ) : (
            <ul className="RecommendationsWidget-list">
              {discussions.map((discussion) => (
                <li className="RecommendationsWidget-item" key={discussion.id}>
                  <Link className="RecommendationsWidget-itemLink" href={app.route('discussion', { id: discussion.id, slug: discussion.slug })}>
                    {discussion.title}
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </div>
      </section>
    );
  }

  content() {
    if (this.loading) return <LoadingIndicator />;

    if (this.error) {
      return (
        <div className="RecommendationsWidget-error">
          {app.translator.trans('lcoy-recommendations.forum.widget.load_error')}
          <Button className="Button Button--link" onclick={() => this.refresh()}>
            {app.translator.trans('lcoy-recommendations.forum.widget.retry')}
          </Button>
        </div>
      );
    }

    return (
      <div className="RecommendationsWidget-sections">
        {this.renderSection('lcoy-recommendations.forum.widget.col_latest', this.latest)}
        {this.renderSection('lcoy-recommendations.forum.widget.col_most_viewed', this.mostViewed)}
      </div>
    );
  }
}
