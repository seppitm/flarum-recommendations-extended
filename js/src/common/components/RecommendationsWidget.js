import app from 'flarum/forum/app';
import Widget from 'ext:fof/forum-widgets-core/common/components/Widget';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/utils/humanTime';
import abbreviateNumber from 'flarum/common/utils/abbreviateNumber';

const META_RENDERERS = {
  recommended(d) {
    return (
      <span className="RecommendationsWidget-comments">
        <i className="icon far fa-comment" />
        {abbreviateNumber(d.commentCount)}
      </span>
    );
  },
  latest(d) {
    const date = d.createdAt ? new Date(d.createdAt) : null;
    return date ? <span className="RecommendationsWidget-time">{humanTime(date)}</span> : null;
  },
  mostViewed(d) {
    return (
      <span className="RecommendationsWidget-views">
        <i className="icon far fa-eye" />
        {abbreviateNumber(d.viewCount)}
      </span>
    );
  },
};

export default class RecommendationsWidget extends Widget {
  oninit(vnode) {
    super.oninit(vnode);

    this.recommended = [];
    this.latest = [];
    this.mostViewed = [];
    this.loading = true;
    this.error = false;
    this.pollTimer = null;
    this.pollInterval = 15 * 60000; // 默认 15 分钟
    this.onVisibilityChange = this.onVisibilityChange.bind(this);
  }

  oncreate(vnode) {
    super.oncreate(vnode);

    const ttl = parseInt(app.forum.attribute('lcoy-recommendations.cacheTtl'), 10);
    this.pollInterval = (isNaN(ttl) ? 15 : ttl) * 60000;
    this.refresh(false);
    this.startPolling();

    document.addEventListener('visibilitychange', this.onVisibilityChange);
  }

  onremove(vnode) {
    super.onremove(vnode);
    this.stopPolling();
    document.removeEventListener('visibilitychange', this.onVisibilityChange);
  }

  onVisibilityChange() {
    if (document.hidden) {
      this.stopPolling();
    } else {
      this.refresh(true);
      this.startPolling();
    }
  }

  startPolling() {
    this.stopPolling();
    if (this.pollInterval > 0) {
      const schedule = () => {
        this.pollTimer = setTimeout(() => {
          this.refresh(true);
          schedule();
        }, this.pollInterval);
      };
      schedule();
    }
  }

  stopPolling() {
    if (this.pollTimer) {
      clearTimeout(this.pollTimer);
      this.pollTimer = null;
    }
  }

  className() {
    return 'RecommendationsWidget';
  }

  icon() {
    return 'fas fa-star';
  }

  title() {
    return app.translator.trans('lcoy-recommendations.forum.widget.title');
  }

  apiEndpoint() {
    return app.forum.attribute('apiUrl') + '/lcoy-recommendations';
  }

  refresh(silent = false) {
    if (!silent) {
      this.loading = true;
      m.redraw();
    }
    this.error = false;

    app.request({
      method: 'GET',
      url: this.apiEndpoint(),
    })
      .then((result) => {
        this.recommended = result.recommended || [];
        this.latest = result.latest || [];
        this.mostViewed = result.mostViewed || [];
        this.loading = false;
        m.redraw();
      })
      .catch(() => {
        this.loading = false;
        this.error = true;
        m.redraw();
      });
  }

  renderItem(discussion, meta) {
    const user = discussion.user;

    return (
      <li className="RecommendationsWidget-item">
        <Link className="RecommendationsWidget-itemLink" href={app.route('discussion', { id: discussion.id, slug: discussion.slug })}>
          {user ? (
            <img
              className="RecommendationsWidget-avatar"
              src={user.avatarUrl || ''}
              alt={user.displayName}
              loading="lazy"
            />
          ) : (
            <span className="RecommendationsWidget-avatar Avatar" />
          )}
          <span className="RecommendationsWidget-title">{discussion.title}</span>
          {meta ? <span className="RecommendationsWidget-meta">{meta}</span> : null}
        </Link>
      </li>
    );
  }

  renderColumn(titleKey, icon, discussions, metaKey) {
    const t = app.translator;
    const renderMeta = META_RENDERERS[metaKey];

    return (
      <div className="RecommendationsWidget-column">
        <div className="RecommendationsWidget-columnHeader">
          <span className={'icon ' + icon} />
          <span>{t.trans(titleKey)}</span>
        </div>
        <div className="RecommendationsWidget-columnBody">
          {discussions.length === 0 ? (
            <div className="RecommendationsWidget-empty">
              {t.trans('lcoy-recommendations.forum.widget.empty')}
            </div>
          ) : (
            <ul className="RecommendationsWidget-list">
              {discussions.map((d) => this.renderItem(d, renderMeta ? renderMeta(d) : null))}
            </ul>
          )}
        </div>
      </div>
    );
  }

  content() {
    if (this.loading) {
      return <LoadingIndicator />;
    }

    if (this.error) {
      return (
        <div className="RecommendationsWidget-error">
          {app.translator.trans('lcoy-recommendations.forum.widget.load_error')}
        </div>
      );
    }

    return (
      <div className="RecommendationsWidget-columns">
        {this.renderColumn('lcoy-recommendations.forum.widget.col_recommended', 'fas fa-star', this.recommended, 'recommended')}
        {this.renderColumn('lcoy-recommendations.forum.widget.col_latest', 'fas fa-clock', this.latest, 'latest')}
        {this.renderColumn('lcoy-recommendations.forum.widget.col_most_viewed', 'fas fa-fire', this.mostViewed, 'mostViewed')}
      </div>
    );
  }
}
