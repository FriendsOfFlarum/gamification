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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use FoF\Gamification\Jobs\ConvertLikesToUpvotes;
use FoF\Gamification\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Votes that come and go without anybody pressing a vote button: the automatic
 * upvote, a deleted post and converted likes.
 */
class PointRecountTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareGamifiedDiscussion();
    }

    private function reply(int $discussionId = 1): int
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json'            => ['data' => [
                'type'          => 'posts',
                'attributes'    => ['content' => 'An automatically upvoted reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussionId]]],
            ]],
        ]))->getStatusCode();
    }

    private function startDiscussion(int $tagId): object
    {
        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json'            => ['data' => [
                'type'          => 'discussions',
                'attributes'    => ['title' => 'A new discussion', 'content' => 'With a first post'],
                'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => (string) $tagId]]]],
            ]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $id = json_decode((string) $response->getBody(), true)['data']['id'];

        return $this->database()->table('discussions')->where('id', $id)->first();
    }

    #[Test]
    public function an_automatic_upvote_counts_straight_away(): void
    {
        $this->setting('fof-gamification.autoUpvotePosts', '1');

        $this->assertSame(201, $this->reply());

        $this->assertSame(1, $this->points(1));
        $this->assertSame([1], $this->rankIds(1));
    }

    #[Test]
    public function an_automatic_upvote_counts_for_a_new_discussion(): void
    {
        $this->setting('fof-gamification.autoUpvotePosts', '1');

        $discussion = $this->startDiscussion(self::GAMIFIED_TAG);

        $this->assertSame(1, (int) $discussion->votes);
        $this->assertGreaterThan(0, (float) $discussion->trending);
        $this->assertSame(1, $this->points(1));
    }

    #[Test]
    public function posts_outside_the_enabled_tags_are_not_upvoted(): void
    {
        $this->setting('fof-gamification.autoUpvotePosts', '1');

        $discussion = $this->startDiscussion(self::PLAIN_TAG);

        $this->assertSame(0, (int) $discussion->votes);
        $this->assertSame(0, $this->points(1));
        $this->assertSame(0, $this->database()->table('post_votes')->count());
    }

    #[Test]
    public function deleting_a_post_takes_back_the_points_it_earned(): void
    {
        $this->setting('fof-gamification.firstPostOnly', '0');

        $this->vote(self::VOTER, 'up', 1);
        $this->vote(self::VOTER, 'up', 2);
        $this->assertSame(2, $this->points(self::AUTHOR));

        $response = $this->send($this->request('DELETE', '/api/posts/2', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(1, $this->points(self::AUTHOR));
        $this->assertSame([1], $this->rankIds(self::AUTHOR));
    }

    #[Test]
    public function a_post_whose_author_is_gone_can_be_deleted(): void
    {
        $this->app();
        $this->database()->table('posts')->where('id', 2)->update(['user_id' => null]);

        $response = $this->send($this->request('DELETE', '/api/posts/2', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function converted_likes_count_towards_points_ranks_and_discussions(): void
    {
        $this->extension('flarum-likes');
        $this->prepareDatabase([
            'post_likes' => [
                ['post_id' => 1, 'user_id' => 1, 'created_at' => Carbon::now()],
                ['post_id' => 1, 'user_id' => self::VOTER, 'created_at' => Carbon::now()],
                ['post_id' => 2, 'user_id' => self::VOTER, 'created_at' => Carbon::now()],
            ],
        ]);

        $this->app()->getContainer()->call([new ConvertLikesToUpvotes(), 'handle']);

        $this->assertSame(3, $this->database()->table('post_votes')->where('value', 1)->count());
        $this->assertSame(3, $this->points(self::AUTHOR));
        $this->assertSame([1], $this->rankIds(self::AUTHOR));

        $discussion = $this->database()->table('discussions')->where('id', 1)->first();
        $this->assertSame(2, (int) $discussion->votes);
        $this->assertGreaterThan(0, (float) $discussion->trending);
        $this->assertEquals(3, $this->database()->table('settings')->where('key', 'fof-gamification.convertedLikes')->value('value'));
    }
}
