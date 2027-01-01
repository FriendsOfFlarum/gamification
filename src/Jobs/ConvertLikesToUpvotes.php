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

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Gamification\Gamification;
use FoF\Gamification\Likes;
use FoF\Gamification\Vote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;

class ConvertLikesToUpvotes implements ShouldQueue
{
    use Queueable;

    protected const CHUNK_SIZE = 500;

    public function handle(SettingsRepositoryInterface $settings, Gamification $gamification): void
    {
        $converted = 0;
        $authors = [];
        $discussions = [];

        Post::query()
            ->whereIn('id', Likes::query()->select('post_id'))
            ->select('id', 'user_id')
            ->chunkById(self::CHUNK_SIZE, function (Collection $posts) use (&$converted, &$authors, &$discussions) {
                $now = Carbon::now();

                $votes = Likes::query()
                    ->whereIn('post_id', $posts->modelKeys())
                    // Likes may have outlived their member while flarum/likes was disabled.
                    ->whereIn('user_id', User::query()->select('id'))
                    ->toBase()
                    ->get(['post_id', 'user_id'])
                    ->map(fn (object $like): array => [
                        'post_id'    => $like->post_id,
                        'user_id'    => $like->user_id,
                        'value'      => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                foreach ($votes->chunk(self::CHUNK_SIZE) as $chunk) {
                    // The base query, so that a vote that was already there keeps its dates.
                    Vote::query()->toBase()->upsert($chunk->values()->all(), ['post_id', 'user_id'], ['value']);
                }

                $converted += $votes->count();
                $authors += $posts->whereNotNull('user_id')->pluck('user_id', 'user_id')->all();
                $discussions[] = Discussion::query()->whereIn('first_post_id', $posts->modelKeys())->pluck('id')->all();
            });

        $gamification->recount(array_values($authors), array_merge(...$discussions));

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
