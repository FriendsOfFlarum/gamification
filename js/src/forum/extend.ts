import commonExtend from '../common/extend';
import Extend from 'flarum/common/extenders';

import UserPageResolver from 'flarum/forum/resolvers/UserPageResolver';
import Discussion from 'flarum/common/models/Discussion';
import Post from 'flarum/common/models/Post';
import User from 'flarum/common/models/User';

import VotesUserPage from './components/VotesUserPage';
import Rank from '../common/models/Rank';
import LeaderboardEntry from '../common/models/LeaderboardEntry';

export default [
  ...commonExtend,

  new Extend.Routes() //
    .add('rankings', '/rankings', () => import('./components/RankingsPage'))
    .add('user.votes', '/u/:username/votes', VotesUserPage, UserPageResolver),

  new Extend.Store() //
    .add('leaderboard-entries', LeaderboardEntry),

  new Extend.Model(Discussion) //
    .attribute<number>('votes')
    .attribute<boolean>('hasUpvoted')
    .attribute<boolean>('hasDownvoted')
    .attribute<boolean>('canVote')
    .attribute<boolean>('seeVotes'),

  new Extend.Model(Post) //
    .hasMany('upvotes')
    .hasMany('downvotes')
    .attribute<number>('votes')
    .attribute<boolean>('canVote')
    .attribute<boolean>('canSeeVotes')
    .attribute<boolean>('hasUpvoted')
    .attribute<boolean>('hasDownvoted')
    .attribute<boolean>('seeVoters'),

  new Extend.Model(User) //
    .attribute<number>('points')
    .hasMany<Rank>('ranks')
    .attribute<boolean>('canHaveVotingNotifications'),
];
