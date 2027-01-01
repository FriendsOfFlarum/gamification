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
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Gamification\Gamification;
use FoF\Gamification\Likes;
use FoF\Gamification\Vote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;

class ConvertLikesToUpvotes implements ShouldQueue
{
    use Queueable;

    protected const CHUNK_SIZE = 500;

    public function handle(SettingsRepositoryInterface $settings, Gamification $gamification): void
    {
        $converted = 0;

        // Likes may have outlived their post or member while flarum/likes was disabled.
        Likes::query()
            ->join('posts', 'posts.id', '=', 'post_likes.post_id')
            ->join('users', 'users.id', '=', 'post_likes.user_id')
            ->orderBy('post_likes.post_id')
            ->orderBy('post_likes.user_id')
            ->select('post_likes.post_id', 'post_likes.user_id')
            ->toBase()
            ->chunk(self::CHUNK_SIZE, function (Collection $likes) use (&$converted) {
                Vote::query()->upsert(
                    $likes->map(fn (object $like): array => ['post_id' => $like->post_id, 'user_id' => $like->user_id, 'value' => 1])->all(),
                    ['post_id', 'user_id'],
                    ['value']
                );

                $converted += $likes->count();
            });

        $likedPosts = Likes::query()->select('post_id');

        $gamification->recount(
            Post::query()->whereIn('id', $likedPosts)->whereNotNull('user_id')->distinct()->pluck('user_id')->all(),
            Discussion::query()->whereIn('first_post_id', $likedPosts)->pluck('id')->all()
        );

        $settings->set('fof-gamification.convertedLikes', $converted);
    }

    /**
     * Leaves the conversion available to start again, rather than stuck on "converting".
     */
    public function failed(): void
    {
        resolve(SettingsRepositoryInterface::class)->delete('fof-gamification.convertedLikes');
    }
}
