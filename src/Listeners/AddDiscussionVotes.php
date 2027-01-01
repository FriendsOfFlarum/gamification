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

use Flarum\Discussion\Event\Started;
use FoF\Gamification\Gamification;
use FoF\Gamification\Vote;

class AddDiscussionVotes
{
    public function __construct(
        protected Gamification $gamification
    ) {
    }

    public function handle(Started $event): void
    {
        $this->gamification->calculateTrending(Vote::updateDiscussionVotes($event->discussion));
    }
}
