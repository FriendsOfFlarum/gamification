import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import type Mithril from 'mithril';
import commonExtend from '../common/extend';
import ConvertLikes from './components/ConvertLikes';
import RankList from './components/RankList';

interface LeaderboardMetric {
  key: string;
  label: string;
}

const trans = (key: string) => app.translator.trans(`fof-gamification.admin.${key}`);

const section = (id: string, tab: string, icon: string) => () => ({
  id,
  tab,
  icon,
  label: trans(`sections.${id}.label`),
  description: trans(`sections.${id}.description`),
});

const toggle = (key: string, section: string, label: string, help?: string) => () => ({
  setting: `fof-gamification.${key}`,
  section,
  type: 'bool' as const,
  label: trans(`page.${label}`),
  help: help && trans(`page.${help}`),
});

/** Flarum Likes may be disabled by now: a forum that switched to this extension still has its likes. */
const canConvertLikes = () => Boolean(app.data['fof-gamification.canConvertLikes']);

const metricOptions = () =>
  Object.fromEntries(
    (app.forum.attribute<LeaderboardMetric[]>('fof-gamification.leaderboardMetrics') || []).map(({ key, label }) => [
      key,
      app.translator.trans(label),
    ])
  ) as Record<string, Mithril.Children>;

const periodOptions = () =>
  Object.fromEntries(
    (app.forum.attribute<string[]>('fof-gamification.leaderboardPeriods') || []).map((period) => [
      period,
      app.translator.trans(`fof-gamification.lib.leaderboard.period.${period}`),
    ])
  ) as Record<string, Mithril.Children>;

const topImage = (place: number) => () => ({
  setting: `fof-gamification.topimage${place}_path`,
  section: 'images',
  type: 'image-upload' as const,
  label: trans(`page.rankings.custom_image_${place}`),
  name: `topimage${place}`,
  routePath: `fof/gamification/topimage${place}`,
  url: () => app.forum.attribute<string | null>(`fof-gamification.topimage${place}Url`),
});

export default [
  ...commonExtend,

  new Extend.Admin()
    .tab(() => ({ id: 'voting', icon: 'fas fa-thumbs-up', label: trans('tabs.voting') }), 30)
    .tab(() => ({ id: 'leaderboard', icon: 'fas fa-trophy', label: trans('tabs.leaderboard') }), 20)
    .tab(() => ({ id: 'rewards', icon: 'fas fa-medal', label: trans('tabs.rewards') }), 10)

    .section(section('rules', 'voting', 'fas fa-check-to-slot'), 100)
    .section(section('appearance', 'voting', 'fas fa-palette'), 90)
    .section(() => (canConvertLikes() ? section('likes', 'voting', 'fas fa-right-left')() : null), 80)
    .section(section('opening_view', 'leaderboard', 'fas fa-ranking-star'), 70)
    .section(section('exclusions', 'leaderboard', 'fas fa-user-slash'), 60)
    .section(section('images', 'leaderboard', 'fas fa-image'), 50)
    .section(section('ranks', 'rewards', 'fas fa-medal'), 40)
    .section(section('groups', 'rewards', 'fas fa-users'), 30)

    .setting(
      () => ({
        setting: 'fof-gamification.enabled-tags',
        section: 'rules',
        type: 'flarum-tags.select-tags',
        label: trans('page.votes.enabled_tags'),
        help: trans('page.votes.enabled_tags_help'),
        options: { requireParentTag: false },
      }),
      100
    )
    .setting(toggle('firstPostOnly', 'rules', 'votes.first_post_only'), 90)
    .setting(toggle('upVotesOnly', 'rules', 'votes.upvotes_only'), 80)
    .setting(toggle('allowSelfVotes', 'rules', 'votes.allow_self_votes'), 70)
    .setting(toggle('autoUpvotePosts', 'rules', 'votes.auto_upvote'), 60)
    .setting(toggle('rateLimit', 'rules', 'votes.rate_limit'), 50)

    .setting(
      () => ({
        setting: 'fof-gamification.iconName',
        section: 'appearance',
        type: 'fof-gamification.vote-icon',
        label: trans('page.votes.icon_name'),
        help: trans('page.votes.icon_help'),
      }),
      100
    )
    .setting(toggle('altPostVotingUi', 'appearance', 'votes.alternate_post_layout'), 90)
    .setting(toggle('showVotesOnDiscussionPage', 'appearance', 'votes.discussion_page'), 80)
    .setting(toggle('useAlternateLayout', 'appearance', 'votes.alternate_layout'), 70)
    .setting(
      () => ({
        setting: 'fof-gamification.iconNameAlt',
        section: 'appearance',
        type: 'fof-gamification.vote-icon',
        label: trans('page.alt_votes.icon_name'),
        help: trans('page.votes.icon_help'),
        visibleWhen: (page) => Boolean(Number(page.setting('fof-gamification.useAlternateLayout')())),
      }),
      60
    )

    .customSetting(() => (canConvertLikes() ? <ConvertLikes /> : null), 0, 'likes')

    .setting(
      () => ({
        setting: 'fof-gamification.defaultMetric',
        section: 'opening_view',
        type: 'select',
        label: trans('page.rankings.default_metric.title'),
        help: trans('page.rankings.default_metric.help'),
        options: metricOptions(),
        default: 'posts',
      }),
      100
    )
    .setting(
      () => ({
        setting: 'fof-gamification.defaultPeriod',
        section: 'opening_view',
        type: 'select',
        label: trans('page.rankings.default_period.title'),
        help: trans('page.rankings.default_period.help'),
        options: periodOptions(),
        default: 'year',
      }),
      90
    )

    .setting(
      () => ({
        setting: 'fof-gamification.excludedUsers',
        section: 'exclusions',
        type: 'fof-gamification.excluded-users',
        label: trans('page.rankings.excluded_users.title'),
        help: trans('page.rankings.excluded_users.help'),
      }),
      100
    )
    .setting(
      () => ({
        setting: 'fof-gamification.excludedGroups',
        section: 'exclusions',
        type: 'fof-gamification.excluded-groups',
        label: trans('page.rankings.excluded_groups.title'),
        help: trans('page.rankings.excluded_groups.help'),
      }),
      90
    )
    .setting(toggle('excludeSuspended', 'exclusions', 'rankings.exclude_suspended', 'rankings.exclude_suspended_help'), 80)

    .setting(topImage(1), 30)
    .setting(topImage(2), 20)
    .setting(topImage(3), 10)

    .customSetting(() => <RankList />, 100, 'ranks')
    .setting(
      () => ({
        setting: 'fof-gamification.rankAmt',
        section: 'ranks',
        type: 'number',
        min: 0,
        label: trans('page.ranks.number_title'),
      }),
      90
    )
    .setting(
      () => ({
        setting: 'fof-gamification.autoAssignedGroups',
        section: 'groups',
        type: 'fof-gamification.auto-assigned-groups',
        help: app.translator.trans('fof-gamification.admin.page.groups.help', { code: <code /> }),
      }),
      100
    )

    .permission(
      () => ({
        icon: 'fas fa-thumbs-up',
        label: app.translator.trans('fof-gamification.admin.permissions.vote_label'),
        permission: 'discussion.votePosts',
      }),
      'reply'
    )
    .permission(
      () => ({
        icon: 'fas fa-thumbs-up',
        label: app.translator.trans('fof-gamification.admin.permissions.see_votes_label'),
        permission: 'discussion.canSeeVotes',
        allowGuest: true,
      }),
      'view'
    )
    .permission(
      () => ({
        icon: 'fas fa-info-circle',
        label: app.translator.trans('fof-gamification.admin.permissions.see_voters_label'),
        permission: 'discussion.canSeeVoters',
        allowGuest: true,
      }),
      'view'
    )
    .permission(
      () => ({
        icon: 'fas fa-trophy',
        label: app.translator.trans('fof-gamification.admin.permissions.see_ranking_page'),
        permission: 'fof.gamification.viewRankingPage',
        allowGuest: true,
      }),
      'view'
    )
    .permission(
      () => ({
        icon: 'fas fa-bell',
        label: app.translator.trans('fof-gamification.admin.permissions.upvote_notifications'),
        permission: 'discussion.upvote_notifications',
      }),
      'view'
    )
    .permission(
      () => ({
        icon: 'fas fa-bell',
        label: app.translator.trans('fof-gamification.admin.permissions.downvote_notifications'),
        permission: 'discussion.downvote_notifications',
      }),
      'view'
    ),
];
