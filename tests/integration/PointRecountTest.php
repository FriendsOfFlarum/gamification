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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Console\ResyncDiscussionVotes;
use FoF\Gamification\Console\ResyncUserVotes;
use FoF\Gamification\Events\UserPointsUpdated;
use FoF\Gamification\Jobs\ConvertLikesToUpvotes;
use FoF\Gamification\Tests\EnhancedTestCase;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class PointRecountTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareGamifiedDiscussion();
    }

    private function reply(int $actor = 1): int
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => $actor,
            'json'            => ['data' => [
                'type'          => 'posts',
                'attributes'    => ['content' => 'An automatically upvoted reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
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
        $this->setting('fof-gamification.firstPostOnly', '0');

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

    #[Test]
    public function replies_are_not_upvoted_while_only_first_posts_have_votes(): void
    {
        $this->setting('fof-gamification.autoUpvotePosts', '1');

        $this->assertSame(201, $this->reply());

        $this->assertSame(0, $this->points(1));
    }

    #[Test]
    public function members_who_may_not_vote_are_not_upvoted(): void
    {
        $this->setting('fof-gamification.autoUpvotePosts', '1');
        $this->setting('fof-gamification.firstPostOnly', '0');
        $this->app();
        $this->database()->table('group_permission')->where('permission', 'discussion.votePosts')->delete();

        $this->assertSame(201, $this->reply(self::VOTER));

        $this->assertSame(0, $this->points(self::VOTER));
    }

    #[Test]
    public function downvotes_are_refused_while_only_upvotes_are_allowed(): void
    {
        $this->setting('fof-gamification.upVotesOnly', '1');

        $this->assertSame(422, $this->vote(self::VOTER, 'down'));
        $this->assertSame(200, $this->vote(self::VOTER, 'up'));
        $this->assertSame(200, $this->vote(self::VOTER, null));
    }

    #[Test]
    public function deleting_a_discussion_takes_back_the_points_it_earned(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->assertSame(1, $this->points(self::AUTHOR));

        $response = $this->send($this->request('DELETE', '/api/discussions/1', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(0, $this->points(self::AUTHOR));
        $this->assertSame([], $this->rankIds(self::AUTHOR));
    }

    #[Test]
    public function deleting_a_voter_takes_back_the_points_they_gave(): void
    {
        $this->vote(self::VOTER, 'up');

        $response = $this->send($this->request('DELETE', '/api/users/'.self::VOTER, ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(0, $this->points(self::AUTHOR));
        $this->assertSame(0, (int) $this->database()->table('discussions')->where('id', 1)->value('votes'));
    }

    #[Test]
    public function converting_likes_refreshes_each_author_once(): void
    {
        $this->extension('flarum-likes');
        $this->prepareDatabase([
            'post_likes' => [
                ['post_id' => 1, 'user_id' => 1, 'created_at' => Carbon::now()],
                ['post_id' => 1, 'user_id' => self::VOTER, 'created_at' => Carbon::now()],
            ],
        ]);

        $refreshed = 0;
        $container = $this->app()->getContainer();
        $container->make(Dispatcher::class)->listen(UserPointsUpdated::class, function () use (&$refreshed) {
            $refreshed++;
        });
        $container->call([new ConvertLikesToUpvotes(), 'handle']);

        $this->assertSame(1, $refreshed);
    }

    #[Test]
    public function the_resync_commands_repair_ranks_and_trending_even_when_votes_match(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->database()->table('rank_users')->delete();
        $this->database()->table('discussions')->update(['trending' => 0]);

        foreach ([ResyncUserVotes::class, ResyncDiscussionVotes::class] as $command) {
            $command = $this->app()->getContainer()->make($command);
            $command->setLaravel($this->app()->getContainer());
            $command->run(new ArrayInput([]), new NullOutput());
        }

        $this->assertSame([1], $this->rankIds(self::AUTHOR));
        $this->assertGreaterThan(0, (float) $this->database()->table('discussions')->where('id', 1)->value('trending'));
    }

    #[Test]
    public function a_vote_that_was_already_there_keeps_its_date_when_likes_are_converted(): void
    {
        $this->extension('flarum-likes');
        $this->prepareDatabase([
            'post_likes' => [['post_id' => 1, 'user_id' => self::VOTER, 'created_at' => Carbon::now()]],
            'post_votes' => [['post_id' => 1, 'user_id' => self::VOTER, 'value' => 1, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00']],
        ]);

        $this->app()->getContainer()->call([new ConvertLikesToUpvotes(), 'handle']);

        $this->assertStringStartsWith('2024-01-01', $this->database()->table('post_votes')->value('updated_at'));
    }

    #[Test]
    public function converted_likes_keep_their_dates(): void
    {
        $this->extension('flarum-likes');
        $this->prepareDatabase([
            'post_likes' => [
                ['post_id' => 1, 'user_id' => 1, 'created_at' => '2023-05-06 07:08:09'],
                ['post_id' => 1, 'user_id' => self::VOTER, 'created_at' => '2023-05-06 07:08:09'],
            ],
            'post_votes' => [['post_id' => 1, 'user_id' => self::VOTER, 'value' => -1, 'created_at' => '2022-01-01 00:00:00', 'updated_at' => '2022-01-01 00:00:00']],
        ]);

        $this->app()->getContainer()->call([new ConvertLikesToUpvotes(), 'handle']);

        $votes = $this->database()->table('post_votes')->get()->keyBy('user_id');
        $this->assertStringStartsWith('2023-05-06', $votes[1]->created_at);
        $this->assertSame(1, (int) $votes[self::VOTER]->value);
        $this->assertStringStartsWith('2022-01-01', $votes[self::VOTER]->created_at);
        $this->assertStringStartsWith('2023-05-06', $votes[self::VOTER]->updated_at);
    }

    #[Test]
    public function converting_many_likes_does_not_query_per_post(): void
    {
        $ids = range(10, 17);
        $now = Carbon::now()->toDateTimeString();

        $this->extension('flarum-likes');
        $this->prepareDatabase([
            User::class       => array_map(fn (int $id) => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1], $ids),
            Discussion::class => array_map(fn (int $id) => ['id' => $id, 'title' => "Discussion $id", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => $id, 'first_post_id' => $id, 'comment_count' => 1], $ids),
            Post::class       => array_map(fn (int $id) => ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'created_at' => $now, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>post</p></t>'], $ids),
            'post_likes'      => array_map(fn (int $id) => ['post_id' => $id, 'user_id' => self::VOTER, 'created_at' => $now], $ids),
        ]);

        $response = $this->send($this->request('POST', '/api/fof/gamification/convert', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());

        foreach ($ids as $id) {
            $this->assertSame(1, $this->points($id));
            $this->assertSame(1, (int) $this->database()->table('discussions')->where('id', $id)->value('votes'));
        }
    }

    #[Test]
    public function deleting_a_rank_takes_it_from_its_members(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->assertSame([1], $this->rankIds(self::AUTHOR));

        $this->assertSame(204, $this->send($this->request('DELETE', '/api/ranks/1', ['authenticatedAs' => 1]))->getStatusCode());

        $this->assertSame([], $this->rankIds(self::AUTHOR));
    }

    /**
     * Every changed total is a row of its own to write.
     */
    protected function allowedRepeatedQueries(): array
    {
        $grammar = $this->database()->getQueryGrammar();

        return array_map(
            fn (string $table) => 'update '.$grammar->wrapTable($table).' set '.$grammar->wrap('votes').' = ?',
            ['users', 'discussions']
        );
    }

    #[Test]
    public function deleting_a_discussion_or_a_voter_does_not_query_per_author(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', '[{"groupId":4,"minPoints":100}]');

        $ids = range(10, 17);
        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            User::class       => array_map(fn (int $id) => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1], $ids),
            Discussion::class => array_map(fn (int $id) => ['id' => $id, 'title' => "Discussion $id", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => $id, 'first_post_id' => $id, 'comment_count' => 1, 'votes' => 1], $ids),
            Post::class       => [
                ...array_map(fn (int $id) => ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'created_at' => $now, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>post</p></t>'], $ids),
                ...array_map(fn (int $id) => ['id' => $id + 100, 'discussion_id' => 1, 'number' => $id, 'created_at' => $now, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>post</p></t>'], $ids),
            ],
            'post_votes'      => [
                ...array_map(fn (int $id) => ['post_id' => $id, 'user_id' => self::VOTER, 'value' => 1], $ids),
                ...array_map(fn (int $id) => ['post_id' => $id + 100, 'user_id' => 1, 'value' => 1], $ids),
            ],
            'gamification_point_grants' => array_map(fn (int $id) => ['user_id' => $id, 'source' => 'quests', 'reason' => 'quest:1', 'points' => $id], $ids),
        ]);

        foreach (['/api/discussions/1', '/api/users/'.self::VOTER] as $path) {
            $this->assertSame(204, $this->send($this->request('DELETE', $path, ['authenticatedAs' => 1]))->getStatusCode());
        }

        $this->assertSame(17, $this->points(17), 'the votes are gone, the grant stays');
        $this->assertSame(0, (int) $this->database()->table('discussions')->where('id', 17)->value('votes'));
    }
}
