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
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Leaderboard\Metric\PostsWritten;
use FoF\Gamification\Leaderboard\MetricRegistry;
use FoF\Gamification\Leaderboard\Period;
use FoF\Gamification\LeaderboardEligibility;
use FoF\Gamification\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;

class LeaderboardCacheTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-12 12:00:00');

        $this->extension('flarum-suspend', 'fof-gamification');
        $this->setting(LeaderboardEligibility::EXCLUDE_SUSPENDED, '1');
        $this->setting(LeaderboardEligibility::EXCLUDED_GROUPS, '[4]');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'D', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 3, 'first_post_id' => 1, 'comment_count' => 3],
            ],
            Post::class => [$this->post(1, 3), $this->post(2, 3), $this->post(3, 4)],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function post(int $id, int $userId): array
    {
        return ['id' => $id, 'discussion_id' => 1, 'number' => $id, 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => $userId, 'type' => 'comment', 'content' => '<t><p>x</p></t>'];
    }

    /**
     * The ranking as the next request sees it: with the cache, but a registry of its own.
     *
     * @return array<int, int>
     */
    private function ranking(Period $period = Period::Day): array
    {
        $container = $this->app()->getContainer();
        $container->forgetInstance(MetricRegistry::class);

        return $container->make(MetricRegistry::class)->ranking($container->make(PostsWritten::class), $period);
    }

    #[Test]
    public function a_ranking_is_reused_until_it_expires(): void
    {
        $this->assertSame([3 => 2, 4 => 1], $this->ranking());

        $this->database()->table('posts')->insert([$this->post(4, 4), $this->post(5, 4)]);

        $this->assertSame([3 => 2, 4 => 1], $this->ranking());

        Carbon::setTestNow(Carbon::now()->addSeconds(MetricRegistry::CACHE_TTL + 1));

        $this->assertSame([4 => 3, 3 => 2], $this->ranking());
    }

    #[Test]
    public function a_new_period_does_not_show_the_last_ones_ranking(): void
    {
        Carbon::setTestNow('2026-08-12 23:59:00');
        $this->assertNotSame([], $this->ranking());

        Carbon::setTestNow('2026-08-13 00:00:00');
        $this->assertSame([], $this->ranking());
    }

    #[Test]
    public function changing_who_is_excluded_takes_effect_at_once(): void
    {
        $this->ranking();

        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
        $settings->set(LeaderboardEligibility::EXCLUDED_USERS, '[3]');

        $this->assertSame([4 => 1], $this->ranking());
    }

    #[Test]
    public function a_member_suspended_since_is_left_out_of_the_cached_ranking(): void
    {
        $this->assertSame(['3', '4'], $this->listedUserIds());

        $this->database()->table('users')->where('id', 3)->update(['suspended_until' => Carbon::now()->addYear()]);

        $this->assertSame(['4'], $this->listedUserIds());
    }

    #[Test]
    public function a_member_excluded_since_has_no_standing(): void
    {
        $this->assertSame(1, $this->board(3)['meta']['standing']['position']);

        $this->database()->table('group_user')->insert(['group_id' => 4, 'user_id' => 3]);

        $this->assertNull($this->board(3)['meta']['standing']);
    }

    /**
     * @return string[]
     */
    private function listedUserIds(): array
    {
        return array_map(fn (array $entry) => $entry['relationships']['user']['data']['id'], $this->board(1)['data']);
    }

    /**
     * @return array<string, mixed>
     */
    private function board(int $actorId): array
    {
        $response = $this->send(
            $this->request('GET', '/api/leaderboard-entries', ['authenticatedAs' => $actorId])
                ->withQueryParams(['filter' => ['metric' => 'posts', 'period' => 'day']])
        );

        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true);
    }
}
