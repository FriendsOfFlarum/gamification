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

use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Gamification\Events\UserPointsUpdated;
use FoF\Gamification\Jobs\AutoAssignUserGroups;
use Illuminate\Contracts\Queue\Queue;

class UpdateAutoAssignedGroups
{
    public function __construct(
        protected Queue $queue,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function handle(UserPointsUpdated $event): void
    {
        if (json_decode($this->settings->get('fof-gamification.autoAssignedGroups') ?: '[]', true)) {
            $this->queue->push((new AutoAssignUserGroups($event->user))->afterCommit());
        }
    }
}
