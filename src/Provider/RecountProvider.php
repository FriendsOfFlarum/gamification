<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Provider;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\User\User;
use FoF\Gamification\Jobs\RecountPoints;
use FoF\Gamification\PointGrant;
use FoF\Gamification\Vote;
use Illuminate\Contracts\Queue\Queue;

/**
 * Recounts who a deleted member voted for, and who was voted for in a deleted discussion. Model
 * events, because flarum/core's own say nothing until the votes are gone.
 */
class RecountProvider extends AbstractServiceProvider
{
    public function boot(): void
    {
        /** @var \WeakMap<User|Discussion, RecountPoints> $recounts */
        $recounts = new \WeakMap();

        User::deleting(function (User $user) use ($recounts) {
            $recounts[$user] = RecountPoints::forVotesBy($user);
        });

        User::deleted(function (User $user) use ($recounts) {
            // SQLite doesn't always enforce foreign keys, and the ranks have none.
            Vote::query()->where('user_id', $user->id)->delete();
            PointGrant::query()->where('user_id', $user->id)->delete();
            $user->getConnection()->table('rank_users')->where('user_id', $user->id)->delete();

            $this->queue($recounts[$user] ?? null);
        });

        Discussion::deleting(function (Discussion $discussion) use ($recounts) {
            $recounts[$discussion] = RecountPoints::forVotesIn($discussion);
        });

        Discussion::deleted(function (Discussion $discussion) use ($recounts) {
            $this->queue($recounts[$discussion] ?? null);
        });
    }

    protected function queue(?RecountPoints $recount): void
    {
        $recount?->queueOn($this->container->make(Queue::class));
    }
}
