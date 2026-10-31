import app from 'flarum/forum/app';
import Widget from 'ext:fof/forum-widgets-core/common/components/Widget';
import Link from 'flarum/common/components/Link';
import Avatar from 'flarum/common/components/Avatar';
import User from 'flarum/common/models/User';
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

    this.error = false;
    this._refreshing = false;
    // 记录加载失败的旧头像 URL（后端缓存快照可能指向已删除的文件）
    this._failedAvatars = new Set();

    // 优先从页面 payload 读取（缓存命中时零请求即时渲染）
    const payload = app.forum.attribute('lcoy-recommendations-data');

    if (payload) {
      this.applyData(payload);
      this.loading = false;
    } else {
      this.applyData({});
      this.loading = true;
    }
  }

  applyData(result) {
    this.recommended = result.recommended || [];
    this.latest = result.latest || [];
    this.mostViewed = result.mostViewed || [];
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

  title() {
    // 留空：FoF Widget 的 header() 仅在 title 非空时渲染，三栏列头即标题
    return '';
  }

  apiEndpoint() {
    return app.forum.attribute('apiUrl') + '/lcoy-recommendations';
  }

  refresh() {
    if (this._refreshing) return;
    this._refreshing = true;

    app
      .request({
        method: 'GET',
        url: this.apiEndpoint(),
      })
      .then((result) => {
        this.applyData(result);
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
    const data = discussion.user;
    const rawUrl = data && data.avatarUrl ? data.avatarUrl : null;
    const avatarUrl = rawUrl && !this._failedAvatars.has(rawUrl) ? rawUrl : null;

    // 复用官方 Avatar 组件：无头像时渲染「首字母 + 由用户名生成的背景色」，
    // 与 Flarum 2.x 默认头像保持一致（1.x 的空 span 写法在 2.x 下会显示空白）
    const user = data
      ? new User({
          type: 'users',
          id: String(data.id),
          attributes: {
            displayName: data.displayName,
            avatarUrl,
          },
        })
      : null;

    return (
      <li className="RecommendationsWidget-item">
        <Link className="RecommendationsWidget-itemLink" href={app.route('discussion', { id: discussion.id, slug: discussion.slug })}>
          <Avatar
            user={user}
            className="RecommendationsWidget-avatar"
            onerror={() => {
              // 缓存快照中的头像已被删除 → 降级为首字母头像（事件处理器自带重绘）
              if (avatarUrl) this._failedAvatars.add(avatarUrl);
            }}
          />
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
            <div className="RecommendationsWidget-empty">{t.trans('lcoy-recommendations.forum.widget.empty')}</div>
          ) : (
            <ul className="RecommendationsWidget-list">{discussions.map((d) => this.renderItem(d, renderMeta ? renderMeta(d) : null))}</ul>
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
      return <div className="RecommendationsWidget-error">{app.translator.trans('lcoy-recommendations.forum.widget.load_error')}</div>;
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
