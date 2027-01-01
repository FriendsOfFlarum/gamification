<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\Gamification\EnabledTags;
use FoF\Gamification\Tests\EnhancedTestCase;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Each discussion has an author and a tag of its own, so that no shared record hides a query per discussion.
 */
class FirstPostFallbackQueryCountTest extends EnhancedTestCase
{
    private const ITEMS = 20;
    private const MEMBER = 2;

    /** @var string[]|null */
    private ?array $log = null;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-gamification');

        $this->setting(EnabledTags::SETTING, json_encode(array_map('strval', [...range(1, self::ITEMS), 30, 40])));

        $now = Carbon::now()->toDateTimeString();
        $users = $tags = $discussions = $posts = $discussionTags = $votes = [];

        $users[] = ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'is_email_confirmed' => 1];

        for ($i = 1; $i <= self::ITEMS; $i++) {
            $authorId = 10 + $i;
            $discussionId = 100 + $i;
            $postId = 100 + $i;

            $users[] = ['id' => $authorId, 'username' => "author$i", 'email' => "author$i@machine.local", 'is_email_confirmed' => 1];
            $tags[] = ['id' => $i, 'name' => "Tag $i", 'slug' => "tag-$i", 'position' => $i, 'is_restricted' => 0, 'last_posted_discussion_id' => $discussionId, 'last_posted_at' => $now];

            $discussions[] = ['id' => $discussionId, 'title' => "D$discussionId", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => $authorId, 'first_post_id' => $i % 2 ? null : $postId, 'comment_count' => 1, 'is_private' => 0];
            $posts[] = ['id' => $postId, 'discussion_id' => $discussionId, 'number' => 1, 'created_at' => $now, 'user_id' => $authorId, 'type' => 'comment', 'content' => '<t><p>x</p></t>'];
            $discussionTags[] = ['discussion_id' => $discussionId, 'tag_id' => $i];
            $votes[] = ['post_id' => $postId, 'user_id' => self::MEMBER, 'value' => 1];
        }

        // Older than the rest, so that it always sorts after them.
        $earlier = Carbon::now()->subDay()->toDateTimeString();
        $discussions[] = ['id' => 1, 'title' => 'Imported', 'created_at' => $earlier, 'last_posted_at' => $earlier, 'user_id' => 11, 'first_post_id' => null, 'comment_count' => 1, 'is_private' => 0];
        $posts[] = ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => $earlier, 'user_id' => 11, 'type' => 'comment', 'content' => '<t><p>x</p></t>'];
        $votes[] = ['post_id' => 1, 'user_id' => self::MEMBER, 'value' => 1];
        $discussionTags[] = ['discussion_id' => 1, 'tag_id' => 1];

        $this->prepareDatabase([
            User::class  => $users,
            Group::class => [
                ['id' => 101, 'name_singular' => 'Voter', 'name_plural' => 'Voters'],
            ],
            'group_user' => [
                ['user_id' => self::MEMBER, 'group_id' => 101],
            ],
            'group_permission' => [
                ['group_id' => 101, 'permission' => 'discussion.votePosts'],
                ['group_id' => 101, 'permission' => 'discussion.canSeeVotes'],
            ],
            Tag::class        => $tags,
            Discussion::class => $discussions,
            Post::class       => $posts,
            'discussion_tag'  => $discussionTags,
            'post_votes'      => $votes,
        ]);
    }

    /**
     * Give every discussion the same kind of first post: a page mixing them runs both the eager load and
     * the lookup, which a page of one can't.
     */
    private function firstPosts(string $kind): void
    {
        $discussions = $this->database()->table('discussions')->where('id', '>', 100);

        $kind === 'missing'
            ? $discussions->update(['first_post_id' => null])
            : $discussions->update(['first_post_id' => $this->database()->raw($this->database()->getQueryGrammar()->wrap('id'))]);

        if ($kind === 'hidden') {
            $this->database()->table('posts')->where('id', '>', 100)->update(['hidden_at' => Carbon::now()]);
        }
    }

    private function listenForQueries(): void
    {
        $this->app()->getContainer()->make('events')->listen(QueryExecuted::class, function (QueryExecuted $query) {
            if ($this->log !== null) {
                $this->log[] = $query->sql;
            }
        });
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string[]} */
    private function measure(string $path, array $query, ?int $actor): array
    {
        $this->log = [];
        $response = $this->send(
            $this->request('GET', $path, $actor ? ['authenticatedAs' => $actor] : [])->withQueryParams($query)
        );
        $log = $this->log;
        $this->log = null;

        $this->assertEquals(200, $response->getStatusCode());

        return [count($log), json_decode($response->getBody()->getContents(), true), $log];
    }

    /** @return array<int, array<string, mixed>> discussions by id, primary or included */
    private static function discussions(array $body): array
    {
        $byId = [];

        foreach ([...$body['data'], ...($body['included'] ?? [])] as $row) {
            if ($row['type'] === 'discussions') {
                $byId[(int) $row['id']] = $row;
            }
        }

        return $byId;
    }

    public static function pagedLists(): array
    {
        $lists = [
            'discussions'              => ['/api/discussions', []],
            'posts across discussions' => ['/api/posts', ['filter' => ['id' => implode(',', range(101, 100 + self::ITEMS))]]],
            'tags'                     => ['/api/tags', ['include' => 'children,lastPostedDiscussion,parent']],
        ];
        $cases = [];

        foreach ($lists as $name => [$path, $query]) {
            foreach (['guest' => null, 'member' => self::MEMBER, 'admin' => 1] as $who => $actor) {
                foreach (['set', 'missing', 'hidden'] as $kind) {
                    // Only the admin can list posts that are all hidden.
                    if ($name !== 'posts across discussions' || $kind !== 'hidden' || $actor === 1) {
                        $cases["$name, $who, first post $kind"] = [$path, $query, $actor, $kind];
                    }
                }
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('pagedLists')]
    public function the_query_count_does_not_grow_with_the_page(string $path, array $query, ?int $actor, string $kind)
    {
        $this->firstPosts($kind);
        $this->listenForQueries();

        // The first request pays one-off costs. The full page goes before the page of one, so that
        // anything it leaves cached can't hide a query per item.
        $this->measure($path, $query + ['page' => ['limit' => 1]], $actor);
        [$many, $manyBody, $log] = $this->measure($path, $query + ['page' => ['limit' => self::ITEMS]], $actor);
        [$one, $oneBody] = $this->measure($path, $query + ['page' => ['limit' => 1]], $actor);

        $this->assertCount(self::ITEMS, self::discussions($manyBody));
        $this->assertCount(1, self::discussions($oneBody));

        $this->assertSame($one, $many, "1 item ran $one queries, ".self::ITEMS." ran $many:\n".implode("\n", $log));
    }

    public static function voteStateLists(): array
    {
        $ids = implode(',', [...range(101, 100 + self::ITEMS), 301, 400]);

        return [
            'discussions'              => ['/api/discussions', ['page' => ['limit' => 50]]],
            'posts across discussions' => ['/api/posts', ['filter' => ['id' => $ids], 'page' => ['limit' => 50]]],
            'tags'                     => ['/api/tags', ['include' => 'lastPostedDiscussion']],
        ];
    }

    #[Test]
    #[DataProvider('voteStateLists')]
    public function the_batched_lookup_serves_each_actor_their_own_vote_state(string $path, array $query)
    {
        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 30, 'name' => 'Downvoted', 'slug' => 'downvoted', 'position' => 30, 'is_restricted' => 0, 'last_posted_discussion_id' => 300, 'last_posted_at' => $now],
                ['id' => 40, 'name' => 'Empty', 'slug' => 'empty', 'position' => 40, 'is_restricted' => 0, 'last_posted_discussion_id' => 400, 'last_posted_at' => $now],
            ],
            Discussion::class => [
                // Its first post isn't numbered 1, as when the original was deleted.
                ['id' => 300, 'title' => 'Downvoted', 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 11, 'first_post_id' => 301, 'comment_count' => 1, 'is_private' => 0],
                // Neither first_post_id nor a post numbered 1.
                ['id' => 400, 'title' => 'No first post', 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 11, 'first_post_id' => null, 'comment_count' => 1, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 301, 'discussion_id' => 300, 'number' => 2, 'created_at' => $now, 'user_id' => 11, 'type' => 'comment', 'content' => '<t><p>x</p></t>'],
                ['id' => 400, 'discussion_id' => 400, 'number' => 2, 'created_at' => $now, 'user_id' => 11, 'type' => 'comment', 'content' => '<t><p>x</p></t>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 300, 'tag_id' => 30],
                ['discussion_id' => 400, 'tag_id' => 40],
            ],
            'post_votes' => [
                ['post_id' => 301, 'user_id' => self::MEMBER, 'value' => -1],
                // Others' votes, on a first post that is looked up (101) and one that is loaded (102).
                ['post_id' => 101, 'user_id' => 11, 'value' => -1],
                ['post_id' => 102, 'user_id' => 12, 'value' => -1],
                ['post_id' => 101, 'user_id' => 1, 'value' => -1],
            ],
        ]);

        $voted = range(101, 100 + self::ITEMS);
        if ($path === '/api/discussions') {
            // The index also lists the imported discussion.
            $voted[] = 1;
        }

        $member = self::discussions($this->measure($path, $query, self::MEMBER)[1]);
        $this->assertCount(count($voted) + 2, $member);

        foreach ($voted as $id) {
            $attributes = $member[$id]['attributes'];
            $this->assertTrue($attributes['hasUpvoted'], "discussion $id carries the member's upvote");
            $this->assertFalse($attributes['hasDownvoted'], "discussion $id carries no downvote of the member's");
            $this->assertTrue($attributes['canVote'], "the member can vote on discussion $id");
        }

        $this->assertFalse($member[300]['attributes']['hasUpvoted']);
        $this->assertTrue($member[300]['attributes']['hasDownvoted'], 'a resolved first post keeps its own vote');

        $this->assertFalse($member[400]['attributes']['hasUpvoted']);
        $this->assertFalse($member[400]['attributes']['hasDownvoted']);
        $this->assertFalse($member[400]['attributes']['canVote'], 'there is nothing to vote on without a first post');

        $admin = self::discussions($this->measure($path, $query, 1)[1]);
        $this->assertCount(count($voted) + 2, $admin);
        $this->assertTrue($admin[101]['attributes']['hasDownvoted']);
        $this->assertFalse($admin[101]['attributes']['hasUpvoted']);
        $this->assertFalse($admin[102]['attributes']['hasDownvoted']);
        $this->assertFalse($admin[102]['attributes']['hasUpvoted']);
        $this->assertTrue($admin[102]['attributes']['canVote']);

        $guest = self::discussions($this->measure($path, $query, null)[1]);
        $this->assertCount(count($voted) + 2, $guest);

        foreach ($guest as $id => $discussion) {
            $this->assertArrayNotHasKey('hasUpvoted', $discussion['attributes'], "a guest gets no vote state on discussion $id");
            $this->assertArrayNotHasKey('hasDownvoted', $discussion['attributes'], "a guest gets no vote state on discussion $id");
            $this->assertFalse($discussion['attributes']['canVote'], "a guest cannot vote on discussion $id");
        }
    }

    #[Test]
    public function an_explicit_first_post_include_is_not_replaced_by_the_lookup()
    {
        $body = $this->measure('/api/discussions', ['include' => 'firstPost', 'page' => ['limit' => 50]], self::MEMBER)[1];

        foreach (self::discussions($body) as $id => $discussion) {
            $expected = $id === 1 || $id % 2 ? null : ['type' => 'posts', 'id' => (string) $id];

            $this->assertSame($expected, $discussion['relationships']['firstPost']['data'] ?? null, "discussion $id");
            $this->assertTrue($discussion['attributes']['hasUpvoted'], "discussion $id still reflects the member's upvote");
        }
    }

    /** @return string[] the first-post lookups among the queries */
    private static function lookups(array $log): array
    {
        // MySQL quotes with backticks, SQLite and PostgreSQL with double quotes.
        return array_values(array_filter($log, fn (string $sql) => preg_match('/["`]number["`] = \?/', $sql) === 1));
    }

    /**
     * The control for the test below: with every tag enabled the lookup runs,
     * so the pattern it searches for is known to match on this database.
     */
    #[Test]
    public function a_discussion_inside_the_enabled_tags_is_looked_up()
    {
        $this->listenForQueries();

        $this->assertNotSame([], self::lookups($this->measure('/api/discussions', ['page' => ['limit' => 50]], self::MEMBER)[2]));
    }

    #[Test]
    public function a_discussion_outside_the_enabled_tags_is_not_looked_up()
    {
        // Gamification on the even tags only: the discussions missing their
        // first_post_id (the odd ones, and the imported one) are all outside.
        $this->setting(EnabledTags::SETTING, json_encode(array_map('strval', range(2, self::ITEMS, 2))));

        $this->listenForQueries();

        [, $body, $log] = $this->measure('/api/discussions', ['page' => ['limit' => 50]], self::MEMBER);

        $this->assertCount(self::ITEMS + 1, self::discussions($body));

        foreach (self::discussions($body) as $id => $discussion) {
            if ($id !== 1 && $id % 2 === 0) {
                $this->assertTrue($discussion['attributes']['hasUpvoted'], "discussion $id is gamified");
                $this->assertTrue($discussion['attributes']['canVote'], "discussion $id is gamified");
            } else {
                $this->assertArrayNotHasKey('hasUpvoted', $discussion['attributes'], "discussion $id is not gamified");
                $this->assertFalse($discussion['attributes']['canVote'], "discussion $id is not gamified");
            }
        }

        $this->assertSame([], self::lookups($log), 'only gamified discussions need their first post looked up');
    }

    #[Test]
    public function an_included_first_post_is_served_only_to_those_who_may_see_it()
    {
        $this->firstPosts('hidden');

        $firstPosts = fn (int $actor): array => array_column(array_filter(
            $this->measure('/api/discussions/101', ['include' => 'firstPost'], $actor)[1]['included'] ?? [],
            fn (array $row) => $row['type'] === 'posts'
        ), 'id');

        $this->assertSame(['101'], $firstPosts(1));
        $this->assertSame([], $firstPosts(self::MEMBER));
    }

    public static function hiddenFirstPosts(): array
    {
        return ['numbered 1' => [1], 'renumbered' => [2]];
    }

    #[Test]
    #[DataProvider('hiddenFirstPosts')]
    public function a_member_has_no_vote_on_a_first_post_they_may_not_see(int $number)
    {
        $this->setting('fof-gamification.firstPostOnly', false);
        $this->firstPosts('hidden');
        $this->database()->table('posts')->where('id', 101)->update(['number' => $number]);

        foreach (['/api/discussions' => [], '/api/tags' => ['include' => 'lastPostedDiscussion']] as $path => $query) {
            $attributes = self::discussions($this->measure($path, $query, self::MEMBER)[1])[101]['attributes'];

            $this->assertSame([false, false, false], [$attributes['hasUpvoted'], $attributes['hasDownvoted'], $attributes['canVote']], $path);
        }

        $admin = self::discussions($this->measure('/api/discussions', [], 1)[1])[101]['attributes'];
        $this->assertTrue($admin['canVote'], 'someone who sees the post may vote on it');
    }

    /**
     * Without this, SQLite scans every post for a page of discussions that all lack a first_post_id.
     */
    #[Test]
    public function the_lookup_leaves_out_an_empty_list_of_ids()
    {
        $this->firstPosts('missing');
        $this->listenForQueries();

        $lookups = self::lookups($this->measure('/api/discussions', [], self::MEMBER)[2]);

        $this->assertCount(1, $lookups);
        $this->assertDoesNotMatchRegularExpression('/0 = 1 or|or 0 = 1/', $lookups[0]);
    }

    #[Test]
    public function opening_a_discussion_loads_only_the_actors_own_vote()
    {
        $this->setting('fof-gamification.firstPostOnly', false);
        $this->database()->table('posts')->insert(['id' => 202, 'discussion_id' => 102, 'number' => 2, 'created_at' => Carbon::now(), 'user_id' => 11, 'type' => 'comment', 'content' => '<t><p>x</p></t>']);
        $this->database()->table('discussions')->where('id', 102)->update(['last_post_id' => 202]);
        $this->database()->table('post_votes')->insert([
            ['post_id' => 102, 'user_id' => 11, 'value' => -1],
            ['post_id' => 202, 'user_id' => 11, 'value' => -1],
            ['post_id' => 202, 'user_id' => self::MEMBER, 'value' => 1],
        ]);
        $this->listenForQueries();

        [, $body, $log] = $this->measure('/api/discussions/102', [], self::MEMBER);
        $table = preg_quote($this->database()->getQueryGrammar()->wrapTable('post_votes'), '/');
        $votes = preg_grep("/^select \\* from $table/", $log);
        $lastPost = collect($body['included'])->firstWhere(fn (array $row) => $row['type'] === 'posts' && $row['id'] === '202');

        $this->assertTrue($body['data']['attributes']['hasUpvoted']);
        $this->assertTrue($lastPost['attributes']['hasUpvoted']);
        $this->assertNotSame([], $votes);

        foreach ($votes as $sql) {
            $this->assertMatchesRegularExpression('/["`]user_id["`] = \?/', $sql);
        }
    }
}
