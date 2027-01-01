<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Listeners;

use Flarum\User\Guest;
use FoF\Gamification\Events\PostWasVoted;
use Pusher\Pusher;

/**
 * Tells browsers connected through flarum/pusher to fetch a post whose votes changed.
 *
 * The channel is public, so it carries the post's id only: who voted, and how many did, is for
 * the API to decide per viewer.
 */
class PushNewVote
{
    public function __construct(
        protected Pusher $pusher
    ) {
    }

    public function handle(PostWasVoted $event): void
    {
        if ($event->vote->post?->isVisibleTo(new Guest())) {
            $this->pusher->trigger('public', 'newVote', ['post_id' => $event->vote->post_id]);
        }
    }
}
