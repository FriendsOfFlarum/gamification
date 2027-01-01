import app from 'flarum/forum/app';

import addTrendingSort from './addTrendingSort';
import addVoteButtons from './addVoteButtons';
import addUpvotesToDiscussion from './addUpvotesToDiscussion';
import addUserInfo from './addUserInfo';
import addPusher from './addPusher';
import extendRealtime from './extendRealtime';
import addAlternateLayout from './addAlternateLayout';
import addVotesSort from './addVotesSort';
import useAlternatePostVoteLayout from './useAlternatePostVoteLayout';
import addNotifications from './addNotifications';
import addVotersToDiscussionPageSideBar from './addVotersToDiscussionPageSideBar';
import addUpvoteTabToUserProfile from './addUpvoteTabToUserProfile';

export { default as extend } from './extend';

app.initializers.add('fof-gamification', () => {
  addVoteButtons();
  addTrendingSort();
  addVotesSort();
  addUserInfo();
  addUpvotesToDiscussion();
  addNotifications();
  addVotersToDiscussionPageSideBar();
  addUpvoteTabToUserProfile();

  addAlternateLayout();

  useAlternatePostVoteLayout();

  if ('flarum-pusher' in flarum.extensions) {
    addPusher();
  }

  if ('flarum-realtime' in flarum.extensions) {
    extendRealtime();
  }
});
