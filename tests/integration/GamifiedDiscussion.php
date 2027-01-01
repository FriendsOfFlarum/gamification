<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\Gamification\EnabledTags;

/**
 * A discussion in a tag with voting enabled: its first post is the author's (2), its reply the voter's (3).
 */
trait GamifiedDiscussion
{
    protected const AUTHOR = 2;
    protected const VOTER = 3;
    protected const GAMIFIED_TAG = 1;
    protected const PLAIN_TAG = 2;

    protected function prepareGamifiedDiscussion(): void
    {
        $now = Carbon::now()->toDateTimeString();

        $this->extension('flarum-tags', 'fof-gamification');
        $this->setting(EnabledTags::SETTING, json_encode([(string) self::GAMIFIED_TAG]));

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::VOTER, 'username' => 'voter', 'email' => 'voter@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.canSeeVotes'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.canSeeVoters'],
            ],
            Tag::class => [
                ['id' => self::GAMIFIED_TAG, 'name' => 'Gamified', 'slug' => 'gamified', 'position' => 0],
                ['id' => self::PLAIN_TAG, 'name' => 'Plain', 'slug' => 'plain', 'position' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Voted on', 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 2],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => self::GAMIFIED_TAG],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => $now, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>first</p></t>'],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'created_at' => $now, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>reply</p></t>'],
            ],
            'ranks' => [
                ['id' => 1, 'points' => 1, 'name' => 'Rookie', 'color' => '#ffffff'],
                ['id' => 2, 'points' => 5, 'name' => 'Pro', 'color' => '#000000'],
            ],
        ]);
    }

    protected function vote(int $actor, ?string $value, int $postId = 1): int
    {
        return $this->send(
            $this->request('PATCH', "/api/posts/$postId", [
                'authenticatedAs' => $actor,
                'json'            => ['data' => ['attributes' => ['vote' => $value]]],
            ])
        )->getStatusCode();
    }

    protected function points(int $userId): int
    {
        return (int) $this->database()->table('users')->where('id', $userId)->value('votes');
    }

    /**
     * @return int[]
     */
    protected function rankIds(int $userId): array
    {
        return $this->database()->table('rank_users')->where('user_id', $userId)
            ->orderBy('rank_id')->pluck('rank_id')->map(fn ($id) => (int) $id)->all();
    }
}
