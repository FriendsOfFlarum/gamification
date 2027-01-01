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

use Flarum\Post\Event\Posted;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Gamification\Access\PostPolicy;
use FoF\Gamification\Gamification;
use FoF\Gamification\Vote;

/**
 * Upvotes a new post on its author's behalf. AddDiscussionVotes brings a new
 * discussion's own tally in step once its first post is known. Whether members may
 * vote for themselves by hand is a setting of its own.
 */
class AddVoteHandler
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Gamification $gamification,
        protected PostPolicy $policy
    ) {
    }

    public function handle(Posted $event): void
    {
        if (!$this->settings->get('fof-gamification.autoUpvotePosts') || !$event->actor?->exists || !$this->policy->allowsVotes($event->actor, $event->post)) {
            return;
        }

        $vote = Vote::build($event->post, $event->actor);
        $vote->value = 1;
        $vote->save();

        if ($event->post->user) {
            $this->gamification->refreshPoints($event->post->user);
        }
    }
}
