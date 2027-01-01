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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Every author has a group of their own, as users with the same groups share one permission lookup.
 */
class VotingNotificationsFieldTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    private const AUTHORS = 10;

    public function setUp(): void
    {
        parent::setUp();
        $this->extension('fof-gamification');

        $now = Carbon::now();
        $users = [$this->normalUser()];
        $groups = $groupUser = $discussions = $posts = [];

        for ($i = 1; $i <= self::AUTHORS; $i++) {
            $id = 100 + $i;
            $at = $now->copy()->subMinutes($i)->toDateTimeString();
            $users[] = ['id' => $id, 'username' => "author$i", 'email' => "author$i@machine.local", 'is_email_confirmed' => 1, 'joined_at' => $at];
            $groups[] = ['id' => $id, 'name_singular' => "G$i", 'name_plural' => "G$i"];
            $groupUser[] = ['user_id' => $id, 'group_id' => $id];
            $discussions[] = ['id' => $i, 'title' => "D$i", 'created_at' => $at, 'last_posted_at' => $at, 'user_id' => $id, 'first_post_id' => $id, 'comment_count' => 1, 'is_private' => 0];
            $posts[] = ['id' => $id, 'discussion_id' => $i, 'number' => 1, 'created_at' => $at, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>first</p></t>'];
        }

        $this->prepareDatabase([
            User::class        => $users,
            Group::class       => $groups,
            'group_user'       => $groupUser,
            'group_permission' => [
                ['group_id' => 101, 'permission' => 'discussion.upvote_notifications'],
            ],
            Discussion::class => $discussions,
            Post::class       => $posts,
        ]);
    }

    /** @return array{int, array<string, mixed>} the number of queries, and the document */
    private function measure(string $path, array $query, ?int $actor): array
    {
        $this->database()->enableQueryLog();
        $this->database()->flushQueryLog();

        $response = $this->send(
            $this->request('GET', $path, $actor ? ['authenticatedAs' => $actor] : [])->withQueryParams($query)
        );
        $this->assertSame(200, $response->getStatusCode());

        return [count($this->database()->getQueryLog()), json_decode((string) $response->getBody(), true)];
    }

    public static function listings(): array
    {
        $signedIn = ['member' => 2, 'admin' => 1];
        $everyone = ['guest' => null] + $signedIn;
        $lists = [
            'users'       => ['/api/users', [], $signedIn],
            'posts'       => ['/api/posts', ['sort' => 'createdAt'], $everyone],
            'discussions' => ['/api/discussions', ['include' => 'firstPost.user'], $everyone],
        ];
        $cases = [];

        foreach ($lists as $name => [$path, $query, $actors]) {
            foreach ($actors as $who => $actor) {
                $cases["$name as $who"] = [$path, $query, $actor];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('listings')]
    public function a_listing_costs_the_same_with_one_author_as_with_many(string $path, array $query, ?int $actor)
    {
        // Pays one-off costs, such as loading the settings, without serializing any author.
        $this->measure('/api', [], $actor);

        [$many, $body] = $this->measure($path, $query, $actor);
        $this->assertCount(self::AUTHORS, $this->authorsIn($body));
        if (isset($query['include'])) {
            $this->assertContains('posts', array_column($body['included'], 'type'), 'The include was applied');
        }

        $this->database()->table('posts')->where('user_id', '>', 101)->delete();
        $this->database()->table('discussions')->where('user_id', '>', 101)->delete();
        $this->database()->table('users')->where('id', '>', 101)->delete();

        [$one, $body] = $this->measure($path, $query, $actor);
        $this->assertCount(1, $this->authorsIn($body));

        $this->assertSame($one, $many);
    }

    private function authorsIn(array $body): array
    {
        return array_filter(
            [...$body['data'], ...($body['included'] ?? [])],
            fn (array $resource) => $resource['type'] === 'users' && $resource['id'] > 100
        );
    }

    private function attributesOf(int $user, int $actor): array
    {
        $response = $this->send($this->request('GET', "/api/users/$user", ['authenticatedAs' => $actor]));

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    #[Test]
    public function a_user_is_told_whether_they_can_have_voting_notifications()
    {
        // The migration grants both to every member.
        $this->database()->table('group_permission')->where('group_id', Group::MEMBER_ID)->whereIn('permission', ['discussion.upvote_notifications', 'discussion.downvote_notifications'])->delete();

        $this->assertTrue($this->attributesOf(101, 101)['canHaveVotingNotifications'], 'Granted through their group');
        $this->assertFalse($this->attributesOf(102, 102)['canHaveVotingNotifications']);
    }

    #[Test]
    public function the_forum_document_carries_it_for_the_signed_in_user()
    {
        $body = json_decode((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 101]))->getBody(), true);
        $actor = collect($body['included'])->firstWhere(fn ($r) => $r['type'] === 'users' && $r['id'] === '101');

        $this->assertTrue($actor['attributes']['canHaveVotingNotifications']);
    }

    #[Test]
    public function nobody_else_is_told()
    {
        $this->assertArrayNotHasKey('canHaveVotingNotifications', $this->attributesOf(101, 2));
        $this->assertArrayNotHasKey('canHaveVotingNotifications', $this->attributesOf(101, 1), 'Not even an admin');
    }
}
