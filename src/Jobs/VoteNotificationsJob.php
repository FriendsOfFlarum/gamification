<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Jobs;

use Flarum\Notification\Notification;
use Flarum\Notification\NotificationSyncer;
use FoF\Gamification\Notification\VoteBlueprint;
use FoF\Gamification\Vote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;

class VoteNotificationsJob implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * The vote goes with its post or its voter, either of which may be deleted before a worker gets here.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        protected Vote $vote
    ) {
    }

    public function handle(NotificationSyncer $notifications): void
    {
        $post = $this->vote->post;
        $voter = $this->vote->user;

        if (!$post || !$voter) {
            return;
        }

        $user = $post->user;

        $notif = Notification::query()->where([
            'from_user_id'  => $voter->id,
            'type'          => 'vote',
            'subject_id'    => $post->id,
        ])->first();

        if ($notif) {
            if ($this->vote->value === 0) {
                $notif->delete();
            } else {
                /** @phpstan-ignore-next-line */
                $notif->data = $this->vote->value;
                $notif->save();
            }
        } elseif ($user && $user->id !== $voter->id && $this->vote->value !== 0) {
            if ($post->isVisibleTo($user) && $user->can('canSeeVoters', $post)) {
                if ($this->vote->value === 1 && $user->can('upvote_notifications', $post->discussion) || $this->vote->value === -1 && $user->can('downvote_notifications', $post->discussion)) {
                    $notifications->sync(
                        new VoteBlueprint($this->vote),
                        [$user]
                    );
                }
            }
        }
    }
}
