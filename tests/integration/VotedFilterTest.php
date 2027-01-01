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
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\Gamification\EnabledTags;
use PHPUnit\Framework\Attributes\Test;

class VotedFilterTest extends TestCase
{
    use GamifiedDiscussion;
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareGamifiedDiscussion();
        $this->setting('fof-gamification.firstPostOnly', false);
        $this->prepareDatabase([
            'post_votes' => [
                ['post_id' => 1, 'user_id' => self::VOTER, 'value' => 1],
                ['post_id' => 2, 'user_id' => self::VOTER, 'value' => 0],
            ],
        ]);
    }

    /**
     * @return string[]
     */
    private function votedOn(int $userId, ?int $actor): array
    {
        $response = $this->send(
            $this->request('GET', '/api/posts', $actor ? ['authenticatedAs' => $actor] : [])
                ->withQueryParams(['filter' => ['voted' => (string) $userId]])
        );

        $this->assertSame(200, $response->getStatusCode());

        return array_column(json_decode($response->getBody()->getContents(), true)['data'], 'id');
    }

    private function revokeSeeingVoters(): void
    {
        $this->database()->table('group_permission')->where('permission', 'discussion.canSeeVoters')->delete();
    }

    #[Test]
    public function it_lists_the_posts_another_member_voted_on_to_those_who_may_see_voters(): void
    {
        $this->app();

        $this->assertSame(['1'], $this->votedOn(self::VOTER, self::AUTHOR));
        $this->assertSame(['1'], $this->votedOn(self::VOTER, 1));
    }

    #[Test]
    public function it_hides_other_members_votes_from_those_who_may_not_see_voters(): void
    {
        $this->app();
        $this->revokeSeeingVoters();

        $this->assertSame([], $this->votedOn(self::VOTER, self::AUTHOR));
        $this->assertSame([], $this->votedOn(self::VOTER, null));
        $this->assertSame(['1'], $this->votedOn(self::VOTER, self::VOTER));
    }

    private function restrictGamifiedTag(string ...$permissions): void
    {
        $this->revokeSeeingVoters();
        $this->database()->table('tags')->where('id', self::GAMIFIED_TAG)->update(['is_restricted' => true]);

        foreach ($permissions as $permission) {
            $this->database()->table('group_permission')->insert([
                'group_id'   => Group::MEMBER_ID,
                'permission' => 'tag'.self::GAMIFIED_TAG.'.'.$permission,
            ]);
        }
    }

    #[Test]
    public function a_tags_own_permission_to_see_voters_is_enough(): void
    {
        $this->app();
        $this->restrictGamifiedTag('viewForum', 'discussion.canSeeVoters');

        $this->assertSame(['1'], $this->votedOn(self::VOTER, self::AUTHOR));
    }

    #[Test]
    public function seeing_a_restricted_tag_is_not_enough_to_see_its_voters(): void
    {
        $this->app();
        $this->restrictGamifiedTag('viewForum');

        $this->assertSame([], $this->votedOn(self::VOTER, self::AUTHOR));
    }

    #[Test]
    public function votes_in_tags_without_voting_are_not_revealed(): void
    {
        $this->setting(EnabledTags::SETTING, json_encode([(string) self::PLAIN_TAG]));
        $this->app();

        $this->assertSame([], $this->votedOn(self::VOTER, 1));
    }

    #[Test]
    public function votes_in_untagged_discussions_are_not_revealed(): void
    {
        $this->app();
        $this->database()->table('discussion_tag')->delete();

        $this->assertSame([], $this->votedOn(self::VOTER, 1));
    }

    #[Test]
    public function negating_it_lists_the_posts_the_member_did_not_vote_on(): void
    {
        $this->prepareDatabase(['post_votes' => [['post_id' => 1, 'user_id' => 1, 'value' => 1]]]);

        $response = $this->send($this->request('GET', '/api/posts', ['authenticatedAs' => self::AUTHOR])
            ->withQueryParams(['filter' => ['-voted' => (string) self::VOTER]]));

        $this->assertSame(['2'], array_column(json_decode((string) $response->getBody(), true)['data'], 'id'));
    }

    #[Test]
    public function it_does_not_guess_at_a_malformed_id(): void
    {
        $response = $this->send($this->request('GET', '/api/posts', ['authenticatedAs' => self::AUTHOR])
            ->withQueryParams(['filter' => ['voted' => self::VOTER.'abc']]));

        $this->assertSame(422, $response->getStatusCode());
    }

    #[Test]
    public function a_page_of_votes_and_voters_does_not_query_per_record(): void
    {
        $now = Carbon::now()->toDateTimeString();
        $ids = range(10, 17);

        $this->prepareDatabase([
            User::class       => array_map(fn (int $id) => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1], range(10, 27)),
            Discussion::class => array_map(fn (int $id) => ['id' => $id, 'title' => "Discussion $id", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => $id, 'first_post_id' => $id, 'comment_count' => 1], $ids),
            'discussion_tag'  => array_map(fn (int $id) => ['discussion_id' => $id, 'tag_id' => self::GAMIFIED_TAG], $ids),
            Post::class       => array_map(fn (int $id) => ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'created_at' => $now, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>post</p></t>'], $ids),
            'post_votes'      => [
                ...array_map(fn (int $id) => ['post_id' => $id, 'user_id' => self::VOTER, 'value' => 1], $ids),
                ...array_map(fn (int $id) => ['post_id' => 1, 'user_id' => $id, 'value' => 1], $ids),
                ...array_map(fn (int $id) => ['post_id' => 1, 'user_id' => $id + 10, 'value' => -1], $ids),
            ],
        ]);

        $this->assertCount(9, $this->votedOn(self::VOTER, self::AUTHOR));

        $response = $this->send($this->request('GET', '/api/posts/1', ['authenticatedAs' => self::AUTHOR])
            ->withQueryParams(['include' => 'upvotes,downvotes']));

        $relationships = json_decode((string) $response->getBody(), true)['data']['relationships'];
        $this->assertCount(9, $relationships['upvotes']['data']);
        $this->assertCount(8, $relationships['downvotes']['data']);
    }

    #[Test]
    public function it_says_nothing_about_a_member_the_actor_may_not_see(): void
    {
        $this->extend((new Extend\ModelVisibility(User::class))->scope(fn ($actor, $query) => $query->where('users.id', '!=', self::VOTER)));

        $this->assertSame([], $this->votedOn(self::VOTER, self::AUTHOR));
    }
}
