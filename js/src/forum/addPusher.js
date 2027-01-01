import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import DiscussionPage from 'flarum/forum/components/DiscussionPage';
import { debounce } from 'flarum/common/utils/throttleDebounce';

const refreshers = {};

const refresh = (postId) => {
  refreshers[postId] ||= debounce(1500, () => app.store.find('posts', postId).then(() => m.redraw()));

  refreshers[postId]();
};

/**
 * Keeps the open discussion's votes up to date through flarum/pusher.
 */
export default function addPusher() {
  const onNewVote = ({ post_id: postId }) => {
    if (app.store.getById('posts', postId)) refresh(postId);
  };

  extend(DiscussionPage.prototype, 'oncreate', () => {
    app.pusher?.then(({ channels }) => channels.main.bind('newVote', onNewVote));
  });

  extend(DiscussionPage.prototype, 'onremove', () => {
    app.pusher?.then(({ channels }) => channels.main.unbind('newVote', onNewVote));
  });
}
