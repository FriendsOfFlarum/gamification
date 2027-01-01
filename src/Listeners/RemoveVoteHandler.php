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

use Flarum\Post\Event\Deleted;
use FoF\Gamification\Gamification;

class RemoveVoteHandler
{
    public function __construct(
        protected Gamification $gamification
    ) {
    }

    public function handle(Deleted $event): void
    {
        $author = $event->post->user;

        // The post's votes went with it, so recounting is all it takes. Saving an author who was
        // deleted in the same request would insert them again.
        if ($author?->exists) {
            $this->gamification->refreshPoints($author);
        }
    }
}
