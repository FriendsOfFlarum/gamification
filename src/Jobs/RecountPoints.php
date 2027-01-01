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

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use FoF\Gamification\Gamification;
use FoF\Gamification\Vote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;

/**
 * Brings members and discussions back in step after votes went away with something else. Build it
 * before the deletion, while the votes still say who is affected, and queue it afterwards.
 */
class RecountPoints implements ShouldQueue
{
    use Queueable;

    /**
     * @param int[] $userIds
     * @param int[] $discussionIds
     */
    public function __construct(
        protected array $userIds,
        protected array $discussionIds = []
    ) {
        $this->afterCommit();
    }

    public static function forVotesBy(User $user): static
    {
        return new static(
            static::authors(Vote::query()->where('post_votes.user_id', $user->id)->where('posts.user_id', '!=', $user->id)),
            // Two queries: together, neither could use its index.
            Discussion::query()
                ->whereIn('first_post_id', Vote::query()->where('user_id', $user->id)->select('post_id'))
                ->pluck('id')
                // flarum/gdpr deletes the member's posts too, and another post becomes the first.
                ->merge(Discussion::query()->where('user_id', $user->id)->pluck('id'))
                ->unique()
                ->values()
                ->all()
        );
    }

    public static function forVotesIn(Discussion $discussion): static
    {
        return new static(static::authors(Vote::query()->where('posts.discussion_id', $discussion->id)));
    }

    public function queueOn(Queue $queue): void
    {
        if ($this->userIds || $this->discussionIds) {
            $queue->push($this);
        }
    }

    public function handle(Gamification $gamification): void
    {
        $gamification->recount($this->userIds, $this->discussionIds);
    }

    /**
     * @param Builder<Vote> $votes
     *
     * @return int[]
     */
    protected static function authors(Builder $votes): array
    {
        return $votes
            ->join('posts', 'posts.id', '=', 'post_votes.post_id')
            ->whereNotNull('posts.user_id')
            ->distinct()
            ->pluck('posts.user_id')
            ->all();
    }
}
