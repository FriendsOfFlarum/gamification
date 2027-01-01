<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification;

use Flarum\Post\Post;
use Flarum\User\User;
use FoF\Gamification\Events\UserPointsUpdated;
use Illuminate\Contracts\Events\Dispatcher;

class Gamification
{
    public function __construct(
        protected Dispatcher $events
    ) {
    }

    /**
     * Reddit's "hot" ranking algorithm, from https://github.com/reddit/reddit.
     *
     * Scores a discussion by vote count decayed against its age, so that a
     * busy old thread does not outrank a lively new one.
     *
     * @param \Flarum\Discussion\Discussion $discussion
     */
    public function calculateTrending(\Flarum\Discussion\Discussion $discussion): void
    {
        $date = strtotime($discussion->created_at);

        $s = $discussion->votes;

        $order = log10(max(abs($s), 1));

        if ($s > 0) {
            $sign = 1;
        } elseif ($s < 0) {
            $sign = -1;
        } else {
            $sign = 0;
        }

        $seconds = $date - 1134028003;

        $discussion->trending = round($order + (($sign * $seconds) / 45000), 10);

        $discussion->save();
    }

    /**
     * Recount a member's points from the votes on their posts, and bring their
     * ranks and automatically assigned groups in step.
     */
    public function refreshPoints(User $user): void
    {
        Vote::updateUserVotes($user)->save();
        Rank::syncFor($user);

        $this->events->dispatch(new UserPointsUpdated($user));
    }

    public function convertLike(int $postId, int $userId): void
    {
        $user = User::find($userId);
        $post = Post::find($postId);

        if (!$post || !$post->user || !$user) {
            return;
        }

        $vote = Vote::build($post, $user);
        $vote->value = 1;
        $vote->save();

        $this->refreshPoints($post->user);

        if ($post->id === $post->discussion->first_post_id) {
            Vote::updateDiscussionVotes($post->discussion)->save();
        }
    }
}
