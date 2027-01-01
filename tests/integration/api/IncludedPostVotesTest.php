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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\EnabledTags;
use FoF\Gamification\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class IncludedPostVotesTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    private const DISCUSSIONS = 8;

    /** The discussion whose reply the member hasn't voted on. */
    private const UNVOTED = 8;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-gamification');
        $this->setting('fof-gamification.firstPostOnly', false);
        // Everywhere. The migration leaves a list of tags behind if an earlier test had them enabled.
        $this->setting(EnabledTags::SETTING, '');

        // Searches without MySQL's full-text index, which leaves out rows that aren't committed.
        $this->setting('search_cjk_mode', true);

        $now = Carbon::now()->toDateTimeString();
        $users = [$this->normalUser()];
        $discussions = $posts = $votes = [];

        for ($i = 1; $i <= self::DISCUSSIONS; $i++) {
            $reply = $author = 100 + $i;
            $users[] = ['id' => $author, 'username' => "author$i", 'email' => "author$i@machine.local", 'is_email_confirmed' => 1];
            $discussions[] = ['id' => $i, 'title' => "Discussion $i", 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => $author, 'first_post_id' => $i, 'last_post_id' => $reply, 'comment_count' => 2];
            $posts[] = ['id' => $i, 'discussion_id' => $i, 'number' => 1, 'created_at' => $now, 'user_id' => $author, 'type' => 'comment', 'content' => '<t><p>opening</p></t>'];
            $posts[] = ['id' => $reply, 'discussion_id' => $i, 'number' => 2, 'created_at' => $now, 'user_id' => $author, 'type' => 'comment', 'content' => '<t><p>lightsail</p></t>'];
            $votes[] = ['post_id' => $reply, 'user_id' => 1, 'value' => $i % 2 ? -1 : 1];

            if ($i !== self::UNVOTED) {
                $votes[] = ['post_id' => $reply, 'user_id' => 2, 'value' => $i % 2 ? 1 : -1];
            }
        }

        $this->prepareDatabase([
            User::class        => $users,
            Discussion::class  => $discussions,
            Post::class        => $posts,
            'group_permission' => [['group_id' => 3, 'permission' => 'discussion.canSeeVotes']],
            'post_votes'       => $votes,
        ]);
    }

    public static function includes(): array
    {
        return [
            'search results' => [['filter' => ['q' => 'lightsail']]],
            'last posts'     => [['include' => 'lastPost']],
        ];
    }

    /** @return array<int, array<string, mixed>> the attributes of the included replies, by post id */
    private function replies(array $query, ?int $actor): array
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions', $actor ? ['authenticatedAs' => $actor] : [])->withQueryParams($query)
        );
        $this->assertSame(200, $response->getStatusCode());

        $posts = array_filter(
            json_decode((string) $response->getBody(), true)['included'],
            fn (array $row) => $row['type'] === 'posts' && $row['id'] > 100
        );
        $this->assertCount(self::DISCUSSIONS, $posts);

        return array_column($posts, 'attributes', 'id');
    }

    #[Test]
    #[DataProvider('includes')]
    public function included_posts_show_the_actors_own_vote(array $query)
    {
        foreach ($this->replies($query, 2) as $id => $reply) {
            $i = $id - 100;
            $expected = $i === self::UNVOTED ? [false, false, 1] : [$i % 2 === 1, $i % 2 === 0, 0];

            $this->assertSame($expected, [$reply['hasUpvoted'], $reply['hasDownvoted'], $reply['votes']], "post $id");
        }
    }

    #[Test]
    #[DataProvider('includes')]
    public function one_query_loads_the_actors_votes_on_all_of_them(array $query)
    {
        $this->database()->enableQueryLog();
        $this->replies($query, 2);

        $table = preg_quote($this->database()->getQueryGrammar()->wrapTable('post_votes'), '/');
        $loads = array_filter(
            array_column($this->database()->getQueryLog(), 'query'),
            // The index loads the votes on the opening posts itself.
            fn (string $sql) => preg_match("/^select \\* from $table .* in \(10/", $sql) === 1
        );

        $this->assertCount(1, $loads);
        $this->assertMatchesRegularExpression('/["`]user_id["`] = \?/', reset($loads));
    }

    #[Test]
    #[DataProvider('includes')]
    public function a_guest_has_no_vote_on_included_posts(array $query)
    {
        $this->database()->table('group_permission')->insert(['group_id' => 2, 'permission' => 'discussion.canSeeVotes']);

        foreach ($this->replies($query, null) as $id => $reply) {
            $this->assertSame([null, null, $id - 100 === self::UNVOTED ? 1 : 0], [$reply['hasUpvoted'], $reply['hasDownvoted'], $reply['votes']]);
        }
    }
}
