import app from 'flarum/forum/app';
import Page, { IPageAttrs } from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import IndexPage from 'flarum/forum/components/IndexPage';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Select from 'flarum/common/components/Select';
import Placeholder from 'flarum/common/components/Placeholder';
import username from 'flarum/common/helpers/username';
import ItemList from 'flarum/common/utils/ItemList';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';

import Icon from 'flarum/common/components/Icon';
import Tooltip from 'flarum/common/components/Tooltip';
import RankingImage from './RankingImage';
import CountUp from './CountUp';
import type User from 'flarum/common/models/User';
import type LeaderboardEntry from '../../common/models/LeaderboardEntry';

interface MetricOption {
  key: string;
  label: string;
  supportsPeriods: boolean;
}

/**
 * The leaderboard.
 *
 * Reads a dedicated endpoint rather than a sorted list of users: the ranking
 * is computed, so an entry's score and position belong to the metric and
 * period being asked for rather than to the person.
 */
export default class RankingsPage extends Page<IPageAttrs> {
  protected entries: LeaderboardEntry[] = [];
  protected limit = 20;

  /** Not the number of entries: members the viewer may not see are left out of them. */
  protected offset = 0;

  protected loading = true;
  protected loadingMore = false;
  protected jumping = false;
  protected hasMore = false;

  protected metric!: string;
  protected period!: string;

  /** Where the viewer stands, or null if they are not on the board. */
  protected standing: { position: number; score: number; toNext: number | null } | null = null;

  /** People worth calling out beyond the top three. */
  protected highlights: Record<
    string,
    { displayName: string; avatarUrl: string | null; slug: string; score?: number; places?: number; days?: number }
  > = {};

  oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
    super.oninit(vnode);

    if (!app.forum.attribute<boolean>('canViewRankingPage')) {
      m.route.set('/');
      return;
    }

    // The metric and period are in the URL so a particular board can be linked
    // to and survives a refresh.
    // Falls back to the admin's configured default rather than whichever
    // metric happens to be first in the list.
    this.metric =
      m.route.param('metric') || app.forum.attribute<string>('fof-gamification.defaultLeaderboardMetric') || this.metrics()[0]?.key || 'posts';
    this.period = m.route.param('period') || app.forum.attribute<string>('fof-gamification.defaultLeaderboardPeriod') || 'year';

    this.load().then(() => {
      this.loading = false;
      m.redraw();
    });
  }

  oncreate(vnode: Mithril.VnodeDOM<IPageAttrs, this>) {
    super.oncreate(vnode);

    app.setTitle(extractText(app.translator.trans('fof-gamification.forum.nav.name')));
    app.setTitleCount(0);
  }

  protected metrics(): MetricOption[] {
    return app.forum.attribute<MetricOption[]>('fof-gamification.leaderboardMetrics') || [];
  }

  protected periods(): string[] {
    return app.forum.attribute<string[]>('fof-gamification.leaderboardPeriods') || [];
  }

  protected currentMetric(): MetricOption | undefined {
    return this.metrics().find((metric) => metric.key === this.metric);
  }

  protected load() {
    return app.store
      .find<LeaderboardEntry[]>('leaderboard-entries', {
        filter: { metric: this.metric, period: this.period },
        page: { offset: this.offset, limit: this.limit },
      })
      .then((results) => {
        this.offset += this.limit;
        this.entries.push(...results);

        // Trust the API's order rather than re-sorting here: sorting each
        // page as it arrives interleaves it with the ones already loaded.
        const payload = (results as any).payload;

        this.hasMore = Boolean(payload?.links?.next);
        this.standing = payload?.meta?.standing ?? null;
        this.highlights = payload?.meta?.highlights ?? {};

        return results;
      })
      .catch(() => {
        this.hasMore = false;
      });
  }

  protected loadMore() {
    this.loadingMore = true;

    this.load().then(() => {
      this.loadingMore = false;
      m.redraw();
    });
  }

  protected changeMetric(metric: string) {
    this.metric = metric;

    // A metric that cannot be limited to a period would silently answer with
    // the all-time figure, so move back to all-time rather than show a period
    // that is not being applied.
    if (!this.currentMetric()?.supportsPeriods) {
      this.period = 'all';
    }

    this.updateRoute();
  }

  protected changePeriod(period: string) {
    this.period = period;
    this.updateRoute();
  }

  /** The route's key includes its parameters, so this opens a new page, which loads itself. */
  protected updateRoute() {
    m.route.set(app.route('rankings', { metric: this.metric, period: this.period }), undefined, { replace: true });
  }

  /**
   * Page forward until the viewer's own row is loaded, then scroll to it.
   *
   * Someone in 87th place would otherwise have to press "load more" four
   * times to find themselves, which is enough friction that most people will
   * not bother.
   */
  protected async jumpToMe() {
    if (!this.standing || this.jumping) return;

    this.jumping = true;

    // Keep loading while their position is beyond what has been fetched.
    //
    // Bounded by hasMore as well as by position: a standing computed a moment
    // before the board can disagree with it — a vote landing in between —
    // and without that guard the loop would keep asking for pages that are
    // not there.
    while (this.offset < this.standing.position && this.hasMore) {
      await this.load();
    }

    this.jumping = false;
    m.redraw();

    // After the redraw, so the row exists to scroll to.
    requestAnimationFrame(() => {
      const row = document.getElementById('RankingsPage-me');

      if (row) {
        row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
      }

      // The board moved under us and the row never arrived. Say so rather
      // than leaving a button that appears to do nothing.
      app.alerts.show({ type: 'error' }, app.translator.trans('fof-gamification.forum.leaderboard.find_me_failed'));
    });
  }

  protected controlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'metric',
      <Select
        className="RankingsPage-metric"
        options={Object.fromEntries(this.metrics().map(({ key, label }) => [key, extractText(app.translator.trans(label))]))}
        value={this.metric}
        onchange={this.changeMetric.bind(this)}
        aria-label={app.translator.trans('fof-gamification.forum.leaderboard.metric_label')}
      />,
      30
    );

    if (this.currentMetric()?.supportsPeriods) {
      items.add(
        'period',
        <Select
          className="RankingsPage-period"
          options={Object.fromEntries(
            this.periods().map((period) => [period, extractText(app.translator.trans(`fof-gamification.lib.leaderboard.period.${period}`))])
          )}
          value={this.period}
          onchange={this.changePeriod.bind(this)}
          aria-label={app.translator.trans('fof-gamification.forum.leaderboard.period_label')}
        />,
        20
      );
    }

    if (this.standing) {
      items.add(
        'findMe',
        <Button className="Button RankingsPage-jump" icon="fas fa-crosshairs" onclick={this.jumpToMe.bind(this)} loading={this.jumping}>
          {app.translator.trans('fof-gamification.forum.leaderboard.find_me', {
            position: this.ordinal(this.standing.position),
          })}
        </Button>,
        10
      );
    }

    return items;
  }

  /**
   * The selected period, phrased to sit inside a sentence.
   *
   * "this month" rather than "This month", because it is read as part of an
   * explanation rather than as the label on a control.
   */
  protected periodName(): string {
    return extractText(app.translator.trans(`fof-gamification.forum.leaderboard.period_phrase.${this.period}`));
  }

  /** The window an award is measured against — "last month", not "this month". */
  protected previousPeriodName(): string {
    return extractText(app.translator.trans(`fof-gamification.forum.leaderboard.period_previous.${this.period}`));
  }

  /**
   * The sentence explaining what an award measures.
   */
  protected highlightHelp(key: string): Mithril.Children {
    return app.translator.trans(`fof-gamification.forum.leaderboard.highlight.${key}_help`, {
      period: this.periodName(),
      previous: this.previousPeriodName(),
    });
  }

  protected highlightItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { climber, consistent, newcomer } = this.highlights;

    if (climber) {
      items.add('climber', this.highlight('climber', 'fas fa-arrow-trend-up', `+${climber.places}`), 30);
    }

    if (consistent) {
      const days = app.translator.trans('fof-gamification.forum.leaderboard.highlight.days', { count: consistent.days });

      items.add('consistent', this.highlight('consistent', 'fas fa-calendar-check', days), 20);
    }

    if (newcomer) {
      items.add('newcomer', this.highlight('newcomer', 'fas fa-seedling', newcomer.score?.toLocaleString()), 10);
    }

    return items;
  }

  protected highlight(key: string, icon: string, value: Mithril.Children): Mithril.Children {
    const { slug, displayName } = this.highlights[key];

    return (
      <li className={`RankingsPage-highlight RankingsPage-highlight--${key}`}>
        <Icon name={icon} className="RankingsPage-highlightIcon" />

        <span className="RankingsPage-highlightBody">
          <span className="RankingsPage-highlightLabel">{app.translator.trans(`fof-gamification.forum.leaderboard.highlight.${key}`)}</span>
          <Link href={app.route('user', { username: slug })} className="RankingsPage-highlightName">
            {displayName}
          </Link>
          <span className="RankingsPage-highlightHelp">{this.highlightHelp(key)}</span>
        </span>

        <span className="RankingsPage-highlightValue">{value}</span>
      </li>
    );
  }

  /**
   * How wide an entry's bar should be, as a percentage.
   *
   * Scaled across the range actually on screen rather than against the
   * leader. The top three are on the podium, so measuring the list against a
   * score that is not in it squeezes every bar into the first third of the
   * track: on a board of 162 down to 66 against a leader of 339, everything
   * lands between 28% and 48% and the differences stop being visible.
   *
   * The floor keeps the last place a bar rather than a sliver, so it still
   * reads as a row with a value.
   */
  protected barWidth(entry: LeaderboardEntry): number {
    const listed = this.listed().map((e) => e.score());

    if (!listed.length) return 100;

    const highest = Math.max(...listed);
    const lowest = Math.min(...listed);

    // Everybody level: a full bar each says that more honestly than an
    // arbitrary fraction would.
    if (highest === lowest) return 100;

    return 8 + ((entry.score() - lowest) / (highest - lowest)) * 92;
  }

  /**
   * The top three, given room to be the point of the page.
   *
   * A leaderboard exists to make first place feel worth having, and a table
   * renders the leader and the person in tenth identically. These are cards,
   * ordered second-first-third so the winner sits highest and in the middle
   * on a wide screen; the ordering is CSS, so they stack 1-2-3 when the row
   * will not fit.
   */
  protected podium(): Mithril.Children {
    const top = this.entries.filter((entry) => entry.position() <= 3);

    if (!top.length) return null;

    return (
      <ol className={`RankingsPage-podium RankingsPage-podium--of${top.length}`}>
        {top.map((entry) => {
          const user = entry.user();
          const position = entry.position();

          if (!user) return null;

          return (
            <li
              className={`RankingsPage-podiumPlace RankingsPage-podiumPlace--${position}`}
              key={entry.id()}
              id={this.isViewer(user) ? 'RankingsPage-me' : undefined}
            >
              <Link href={app.route.user(user)} className="RankingsPage-podiumLink">
                <span className="RankingsPage-podiumMedal">
                  <RankingImage place={position} />
                </span>
                <Avatar user={user} className="RankingsPage-podiumAvatar" />
                <span className="RankingsPage-podiumName">{username(user)}</span>
                <span className="RankingsPage-podiumScore">
                  <CountUp value={entry.score()} />
                </span>
                <span className="RankingsPage-podiumPosition">{this.ordinal(position)}</span>
              </Link>
            </li>
          );
        })}
      </ol>
    );
  }

  /**
   * Which way somebody is going.
   *
   * The part of a leaderboard that stays winnable: climbing three places is
   * an achievement whoever is top, so it is worth more encouragement than the
   * position itself.
   */
  protected movement(entry: LeaderboardEntry): Mithril.Children {
    const raw = entry.movement();

    if (!raw) return null;

    // Arriving on the board is its own event, not a climb from nowhere: it
    // gets a distinct badge rather than a number of places.
    if (raw === 'new') {
      return (
        <Tooltip text={extractText(app.translator.trans('fof-gamification.forum.leaderboard.moved_new_tooltip'))}>
          <span className="RankingsPage-movement RankingsPage-movement--new">
            {app.translator.trans('fof-gamification.forum.leaderboard.moved_new')}
          </span>
        </Tooltip>
      );
    }

    const moved = parseInt(raw, 10);

    if (!moved) return null;

    const climbed = moved > 0;

    return (
      <Tooltip
        text={extractText(
          app.translator.trans(climbed ? 'fof-gamification.forum.leaderboard.moved_up' : 'fof-gamification.forum.leaderboard.moved_down', {
            count: Math.abs(moved),
          })
        )}
      >
        <span className={`RankingsPage-movement RankingsPage-movement--${climbed ? 'up' : 'down'}`}>
          <Icon name={climbed ? 'fas fa-caret-up' : 'fas fa-caret-down'} />
          {Math.abs(moved)}
        </span>
      </Tooltip>
    );
  }

  /** Everybody from fourth down. By position, as members the viewer may not see are missing. */
  protected listed(): LeaderboardEntry[] {
    return this.entries.filter((entry) => entry.position() > 3);
  }

  protected isViewer(user: User): boolean {
    return user.id() === app.session.user?.id();
  }

  protected rows(): Mithril.Children {
    return this.listed().map((entry) => {
      const user = entry.user();
      const position = entry.position();

      if (!user) return null;

      const isViewer = this.isViewer(user);

      return (
        <tr
          className={isViewer ? 'RankingsPage-row RankingsPage-row--you' : 'RankingsPage-row'}
          key={entry.id()}
          id={isViewer ? 'RankingsPage-me' : undefined}
        >
          <td className="rankings-place">
            <span className="rankings-placeInner">
              {this.ordinal(position)}
              {this.movement(entry)}
            </span>
          </td>
          <td className="rankings-user">
            {/* Avatar, name and chip share one flex line so they sit on a
                common centre — the chip used to be a sibling of the link,
                which left it with nothing to align against. */}
            <div className="RankingsPage-identity">
              <Link href={app.route.user(user)} className="RankingsPage-user">
                <Avatar user={user} className="RankingsPage-avatar" />
                <span className="RankingsPage-username">{username(user)}</span>
              </Link>
              {isViewer && <span className="RankingsPage-youChip">{app.translator.trans('fof-gamification.forum.leaderboard.you')}</span>}
            </div>

            {/* The gap belongs to this row: it is a fact about the person
                reading it, so it sits with their name rather than in a
                panel of its own. */}
            {isViewer && this.standing !== null && this.standing.toNext !== null && (
              <span className="RankingsPage-toNext">
                {app.translator.trans('fof-gamification.forum.leaderboard.to_next', { count: this.standing.toNext })}
              </span>
            )}
          </td>
          <td className="rankings-bar">
            {/* Relative to the leader, so the shape of the board is legible
                at a glance rather than having to compare numbers. */}
            <span className="RankingsPage-bar" style={{ width: `${this.barWidth(entry)}%` }} />
          </td>
          <td className="rankings-score">{entry.score().toLocaleString()}</td>
        </tr>
      );
    });
  }

  /**
   * The position as an ordinal.
   *
   * Delegated to Intl so that every locale gets its own rule rather than
   * English suffixes being appended to numbers in languages that do not use
   * them.
   */
  protected ordinal(position: number): Mithril.Children {
    const locale = app.data.locale || 'en';

    try {
      const rules = new Intl.PluralRules(locale, { type: 'ordinal' });

      return app.translator.trans(`fof-gamification.forum.leaderboard.ordinal.${rules.select(position)}`, {
        count: position,
      });
    } catch {
      // A locale Intl does not know: the bare number is still correct, just
      // not decorated.
      return String(position);
    }
  }

  view() {
    const highlights = this.highlightItems();

    return (
      <PageStructure className="RankingsPage" hero={() => IndexPage.prototype.hero()} sidebar={() => <IndexSidebar />}>
        <div className="RankingsPage-controls">{this.controlItems().toArray()}</div>

        {this.loading ? (
          <LoadingIndicator />
        ) : this.entries.length === 0 && !this.hasMore ? (
          <Placeholder text={app.translator.trans('fof-gamification.forum.leaderboard.empty')} />
        ) : (
          <>
            {this.podium()}

            {!highlights.isEmpty() && <ul className="RankingsPage-highlights">{highlights.toArray()}</ul>}

            {this.listed().length > 0 && (
              <table className="rankings">
                <thead>
                  <tr>
                    <th scope="col" className="rankings-place">
                      {app.translator.trans('fof-gamification.forum.ranking.rank')}
                    </th>
                    <th scope="col" className="rankings-user">
                      {app.translator.trans('fof-gamification.forum.ranking.name')}
                    </th>
                    <th scope="col" className="rankings-bar" aria-hidden="true"></th>
                    <th scope="col" className="rankings-score">
                      {this.currentMetric()
                        ? app.translator.trans(this.currentMetric()!.label)
                        : app.translator.trans('fof-gamification.forum.ranking.amount')}
                    </th>
                  </tr>
                </thead>
                <tbody>{this.rows()}</tbody>
              </table>
            )}

            {this.hasMore && (
              <div className="rankings-loadmore">
                {this.loadingMore ? (
                  <LoadingIndicator />
                ) : (
                  <Button className="Button" onclick={this.loadMore.bind(this)}>
                    {app.translator.trans('core.forum.discussion_list.load_more_button')}
                  </Button>
                )}
              </div>
            )}
          </>
        )}
      </PageStructure>
    );
  }
}
