import PostsUserPage from 'flarum/forum/components/PostsUserPage';
import type User from 'flarum/common/models/User';
import type { PostListParams } from 'flarum/forum/states/PostListState';

/**
 * The posts a user has voted on.
 */
export default class VotesUserPage extends PostsUserPage {
  params(user: User): PostListParams {
    return {
      filter: { voted: user.id()! },
    };
  }
}
