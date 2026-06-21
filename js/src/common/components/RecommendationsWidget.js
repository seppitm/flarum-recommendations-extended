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

    // 优先从页面 payload 读取（缓存命中时零请求即时渲染）
    const payload = app.forum.attribute('lcoy-recommendations-data');

    if (payload) {
      this.recommended = payload.recommended || [];
      this.latest = payload.latest || [];
      this.mostViewed = payload.mostViewed || [];
      this.loading = false;
    } else {
      this.recommended = [];
      this.latest = [];
      this.mostViewed = [];
      this.loading = true;
    }

    this.error = false;
    this._refreshing = false;
  }

  oncreate(vnode) {
    super.oncreate(vnode);

    // payload 未命中 → 降级到 XHR 异步加载，不阻塞首屏
    if (this.loading) {
      this.refresh();
    }
  }

  className() {
    return 'RecommendationsWidget';
  }

  icon() {
    return 'fas fa-star';
  }

  title() {
    return '';
  }

  apiEndpoint() {
    return app.forum.attribute('apiUrl') + '/lcoy-recommendations';
  }

  refresh() {
    if (this._refreshing) return;
    this._refreshing = true;

    app.request({
      method: 'GET',
      url: this.apiEndpoint(),
    })
      .then((result) => {
        this.recommended = result.recommended || [];
        this.latest = result.latest || [];
        this.mostViewed = result.mostViewed || [];
        this.loading = false;
        this._refreshing = false;
        m.redraw();
      })
      .catch(() => {
        this.loading = false;
        this.error = true;
        this._refreshing = false;
        m.redraw();
      });
  }

  renderItem(discussion, meta) {
    const user = discussion.user;
    const avatarUrl = user && user.avatarUrl ? user.avatarUrl : null;

    return (
      <li className="RecommendationsWidget-item">
        <Link className="RecommendationsWidget-itemLink" href={app.route('discussion', { id: discussion.id, slug: discussion.slug })}>
          {avatarUrl ? (
            <img
              className="RecommendationsWidget-avatar"
              src={avatarUrl}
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
