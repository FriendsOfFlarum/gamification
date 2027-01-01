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

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Gamification\Gamification;
use FoF\Gamification\Likes;
use FoF\Gamification\Vote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

class ConvertLikesToUpvotes implements ShouldQueue
{
    use Queueable;

    protected const CHUNK_SIZE = 500;

    public function handle(SettingsRepositoryInterface $settings, Gamification $gamification): void
    {
        $converted = 0;
        $authors = [];
        $discussions = [];
        $last = null;

        while (($likes = $this->likesAfter($last))->isNotEmpty()) {
            $this->upvote($likes);

            $converted += $likes->count();
            $authors += $likes->whereNotNull('author_id')->pluck('author_id', 'author_id')->all();
            $discussions += $likes->pluck('discussion_id', 'discussion_id')->all();
            $last = $likes->last();
        }

        $gamification->recount(array_values($authors), array_values($discussions));

        $settings->set('fof-gamification.convertedLikes', $converted);
    }

    /**
     * @return Collection<int, \stdClass>
     */
    protected function likesAfter(?\stdClass $last): Collection
    {
        return Likes::query()
            ->toBase()
            ->join('posts', 'posts.id', '=', 'post_likes.post_id')
            // Likes may have outlived their member while flarum/likes was disabled.
            ->whereIn('post_likes.user_id', User::query()->select('id'))
            ->when($last, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('post_likes.post_id', '>', $last->post_id)
                ->orWhere(fn (Builder $query) => $query
                    ->where('post_likes.post_id', $last->post_id)
                    ->where('post_likes.user_id', '>', $last->user_id))))
            ->orderBy('post_likes.post_id')
            ->orderBy('post_likes.user_id')
            ->limit(static::CHUNK_SIZE)
            ->get(['post_likes.post_id', 'post_likes.user_id', 'post_likes.created_at', 'posts.user_id as author_id', 'posts.discussion_id']);
    }

    /**
     * Dated as the likes were, or the leaderboard would count them all in the period they are converted in.
     *
     * @param Collection<int, \stdClass> $likes
     */
    protected function upvote(Collection $likes): void
    {
        $upvoted = Vote::query()
            ->whereIn('post_id', $likes->pluck('post_id')->unique())
            ->whereIn('user_id', $likes->pluck('user_id')->unique())
            ->where('value', '>', 0)
            ->toBase()
            ->get(['post_id', 'user_id'])
            ->keyBy(fn (\stdClass $vote) => "$vote->post_id-$vote->user_id");

        $votes = $likes
            ->reject(fn (\stdClass $like) => $upvoted->has("$like->post_id-$like->user_id"))
            ->map(fn (\stdClass $like): array => [
                'post_id'    => $like->post_id,
                'user_id'    => $like->user_id,
                'value'      => 1,
                'created_at' => $like->created_at,
                'updated_at' => $like->created_at,
            ]);

        Vote::query()->toBase()->upsert($votes->values()->all(), ['post_id', 'user_id'], ['value', 'updated_at']);
    }

    /**
     * Leaves the conversion available to start again, rather than stuck on "converting".
     */
    public function failed(): void
    {
        resolve(SettingsRepositoryInterface::class)->delete('fof-gamification.convertedLikes');
    }
}
