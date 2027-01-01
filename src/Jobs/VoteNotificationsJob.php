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
use Flarum\Post\Post;
use Flarum\User\User;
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

        $existing = Notification::query()->where([
            'from_user_id'  => $voter->id,
            'type'          => 'vote',
            'subject_id'    => $post->id,
        ])->first();

        if (!$user || !$this->mayBeTold($user, $post, $voter)) {
            if ($existing) {
                $existing->delete();
                Notification::forgetCachedCounts([$existing->user_id]);
            }
        } elseif ($existing) {
            /** @phpstan-ignore-next-line */
            $existing->data = $this->vote->value;
            $existing->save();
        } else {
            $notifications->sync(new VoteBlueprint($this->vote), [$user]);
        }
    }

    protected function mayBeTold(User $user, Post $post, User $voter): bool
    {
        $permission = match ($this->vote->value) {
            1       => 'upvote_notifications',
            -1      => 'downvote_notifications',
            default => null,
        };

        return $permission !== null
            && $user->id !== $voter->id
            && $post->isVisibleTo($user)
            && $user->can('canSeeVoters', $post)
            && $user->can($permission, $post->discussion)
            && User::query()->whereVisibleTo($user)->whereKey($voter->id)->exists();
    }
}
