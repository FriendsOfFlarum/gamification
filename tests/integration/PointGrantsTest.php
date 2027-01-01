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

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Gamification\Events\UserPointsUpdated;
use FoF\Gamification\Gamification;
use FoF\Gamification\Jobs\AutoAssignUserGroups;
use FoF\Gamification\PointGrants;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\Events\JobProcessing;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class PointGrantsTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;

    private const BYSTANDER = 4;
    private const REWARD_GROUP = 102;

    /**
     * The author starts with two points, from the votes on their reply.
     *
     * @param array<string, mixed> $settings
     */
    private function boot(array $settings = []): void
    {
        foreach ($settings as $key => $value) {
            $this->setting($key, $value);
        }

        $this->prepareGamifiedDiscussion();
        $this->prepareDatabase([
            User::class => [
                ['id' => self::BYSTANDER, 'username' => 'bystander', 'email' => 'bystander@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => self::REWARD_GROUP, 'name_singular' => 'Rewarded', 'name_plural' => 'Rewarded'],
            ],
            'post_votes' => [
                ['post_id' => 2, 'user_id' => self::VOTER, 'value' => 1],
                ['post_id' => 2, 'user_id' => self::BYSTANDER, 'value' => 1],
            ],
        ]);

        $this->database()->table('users')->where('id', self::AUTHOR)->update(['votes' => 2]);
    }

    private function grants(): PointGrants
    {
        return $this->app()->getContainer()->make(PointGrants::class);
    }

    private function user(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    private function grantRows(int $id = self::AUTHOR): int
    {
        return $this->database()->table('gamification_point_grants')->where('user_id', $id)->count();
    }

    /** @var int[] the total carried by each UserPointsUpdated, in order */
    private array $pointsUpdates = [];

    /** @var string[] the class of each queued job that ran, in order */
    private array $jobsRun = [];

    private function listen(): void
    {
        $events = $this->app()->getContainer()->make(Dispatcher::class);

        $events->listen(UserPointsUpdated::class, function (UserPointsUpdated $event) {
            $this->pointsUpdates[] = $event->user->votes;
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event) {
            $this->jobsRun[] = $event->job->resolveName();
        });
    }

    #[Test]
    public function a_grant_adds_to_the_points_earned_from_votes()
    {
        $this->boot();

        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10));

        $this->assertSame(12, $this->points(self::AUTHOR), 'two from votes, ten granted');
        $this->assertSame(10, $this->grants()->total($this->user(self::AUTHOR)));
        $this->assertSame(1, $this->grantRows());
    }

    #[Test]
    public function granting_the_same_source_and_reason_twice_gives_the_points_once()
    {
        $this->boot();
        $this->listen();

        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10));

        $author = $this->user(self::AUTHOR);
        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();
        $this->assertFalse($this->grants()->grant($author, 'onramp', 'step:1', 50), 'a repeat is refused, whatever its points');
        $this->assertCount(1, $this->database()->getQueryLog(), 'a repeat costs one lookup and attempts no write');
        $this->database()->disableQueryLog();

        $this->assertSame(12, $this->points(self::AUTHOR));
        $this->assertSame(1, $this->grantRows());
        $this->assertSame([12], $this->pointsUpdates, 'and changes nothing, so announces nothing');
    }

    #[Test]
    public function a_grant_is_identified_by_its_source_as_well_as_its_reason()
    {
        $this->boot();

        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10));
        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'quests', 'step:1', 3));

        $this->assertSame(15, $this->points(self::AUTHOR));
        $this->assertSame(13, $this->grants()->total($this->user(self::AUTHOR)));
    }

    #[Test]
    public function a_grant_that_loses_the_race_to_an_identical_one_is_refused()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);

        // Stands in for a concurrent request: the check misses the grant, so only the unique index stops it.
        $racing = new class($this->app()->getContainer()->make(Gamification::class)) extends PointGrants {
            protected function find(User $user, string $source, string $reason): Builder
            {
                return parent::find($user, $source, $reason)->whereRaw('1 = 0');
            }
        };

        $this->assertFalse($racing->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10));
        $this->assertSame(12, $this->points(self::AUTHOR));
        $this->assertSame(1, $this->grantRows());
    }

    #[Test]
    public function a_grant_may_take_points_away()
    {
        $this->boot();

        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'penalty:1', -5));

        $this->assertSame(-3, $this->points(self::AUTHOR));
        $this->assertSame(-5, $this->grants()->total($this->user(self::AUTHOR)));
    }

    #[Test]
    public function a_grant_survives_the_recount_a_vote_makes()
    {
        $this->boot(['fof-gamification.firstPostOnly' => 0]);

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);

        $this->assertSame(200, $this->vote(self::VOTER, 'up'));
        $this->assertSame(13, $this->points(self::AUTHOR), 'three from votes, ten granted');
    }

    #[Test]
    public function a_grant_survives_the_recount_an_auto_upvote_makes()
    {
        $this->boot(['fof-gamification.autoUpvotePosts' => 1, 'fof-gamification.firstPostOnly' => 0]);

        $this->grants()->grant($this->user(1), 'onramp', 'step:1', 10);

        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json'            => ['data' => [
                'attributes'    => ['content' => 'another reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(11, $this->points(1), 'one from the auto-upvote, ten granted');
    }

    #[Test]
    public function a_grant_survives_a_full_resync()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);

        $this->database()->table('users')->where('id', self::AUTHOR)->update(['votes' => 0]);

        $this->runCommand(['command' => 'fof:gamification:resyncUsers']);

        $this->assertSame(12, $this->points(self::AUTHOR));
    }

    #[Test]
    public function recounting_several_members_reads_their_grants_together()
    {
        $this->boot();

        $granted = [self::AUTHOR => 10, self::VOTER => 7, self::BYSTANDER => -4];

        foreach ($granted as $id => $points) {
            $this->grants()->grant($this->user($id), 'onramp', 'step:1', $points);
        }

        $this->database()->table('users')->update(['votes' => 0]);
        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();
        $this->app()->getContainer()->make(Gamification::class)->recount(array_keys($granted), []);
        $queries = array_filter($this->database()->getQueryLog(), fn (array $query) => str_contains($query['query'], 'gamification_point_grants'));
        $this->database()->disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame([12, 7, -4], array_map($this->points(...), array_keys($granted)));
    }

    #[Test]
    public function a_resync_leaves_members_without_grants_as_they_were()
    {
        $this->boot();

        $output = $this->runCommand(['command' => 'fof:gamification:resyncUsers']);

        $this->assertSame(2, $this->points(self::AUTHOR), 'votes only, as before grants existed');
        $this->assertSame(0, $this->points(self::VOTER));
        $this->assertStringContainsString('Updated 0 users.', $output);
    }

    #[Test]
    public function revoking_a_grant_takes_its_points_back()
    {
        $this->boot();
        $this->listen();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);

        $this->assertTrue($this->grants()->revoke($this->user(self::AUTHOR), 'onramp', 'step:1'));
        $this->assertSame(2, $this->points(self::AUTHOR));
        $this->assertSame(0, $this->grantRows());
        $this->assertSame(0, $this->grants()->total($this->user(self::AUTHOR)));

        $this->assertFalse($this->grants()->revoke($this->user(self::AUTHOR), 'onramp', 'step:1'), 'nothing left to revoke');
        $this->assertSame([12, 2], $this->pointsUpdates, 'one event per change, none for the empty revoke');
    }

    #[Test]
    public function revoking_leaves_other_grants_alone()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);
        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:2', 4);
        $this->grants()->grant($this->user(self::BYSTANDER), 'onramp', 'step:1', 7);

        $this->grants()->revoke($this->user(self::AUTHOR), 'onramp', 'step:1');

        $this->assertSame(6, $this->points(self::AUTHOR));
        $this->assertSame(7, $this->points(self::BYSTANDER));
    }

    #[Test]
    public function a_grant_and_its_revocation_move_the_members_ranks()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 3);
        $this->assertSame([1, 2], $this->rankIds(self::AUTHOR), 'five points reaches the second rank');

        $this->grants()->revoke($this->user(self::AUTHOR), 'onramp', 'step:1');
        $this->assertSame([1], $this->rankIds(self::AUTHOR));

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'penalty:1', -2);
        $this->assertSame([], $this->rankIds(self::AUTHOR));
    }

    #[Test]
    public function a_grant_announces_the_new_points()
    {
        $this->boot(['fof-gamification.autoAssignedGroups' => json_encode([
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 10, 'maxPoints' => null],
        ])]);
        $this->listen();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);

        $this->assertSame([12], $this->pointsUpdates);
        $this->assertSame([AutoAssignUserGroups::class], $this->jobsRun, 'the new total reaches an automatic group');
        $this->assertTrue($this->database()->table('group_user')->where(['user_id' => self::AUTHOR, 'group_id' => self::REWARD_GROUP])->exists());
    }

    #[Test]
    public function a_grant_that_leaves_the_total_unchanged_announces_nothing()
    {
        $this->boot();

        // A stored total that was already out of step: 12 where the votes
        // make 2. Granting 10 recounts to 12, so nothing moved.
        $this->database()->table('users')->where('id', self::AUTHOR)->update(['votes' => 12]);
        $this->listen();

        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10));

        $this->assertSame(12, $this->points(self::AUTHOR));
        $this->assertSame([], $this->pointsUpdates, 'no event');
        $this->assertSame([], $this->jobsRun, 'and no group change');
        $this->assertSame([1, 2], $this->rankIds(self::AUTHOR), 'but the ranks that 12 points had already reached are put right');
    }

    #[Test]
    public function a_grant_in_the_callers_transaction_is_announced_once_that_commits()
    {
        $this->boot(['fof-gamification.autoAssignedGroups' => json_encode([
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 10, 'maxPoints' => null],
        ])]);
        $this->listen();
        $database = $this->database();

        $database->beginTransaction();
        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);
        $database->rollBack();

        $this->assertSame([[], [], 0, 2], [$this->pointsUpdates, $this->jobsRun, $this->grantRows(), $this->points(self::AUTHOR)], 'rolled back');

        $database->beginTransaction();
        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);
        $this->assertSame([[], []], [$this->pointsUpdates, $this->jobsRun], 'not committed yet');
        $database->commit();

        $this->assertSame([[12], [AutoAssignUserGroups::class]], [$this->pointsUpdates, $this->jobsRun], 'committed');
    }

    #[Test]
    public function a_grant_or_revocation_whose_recount_fails_can_be_tried_again()
    {
        $this->boot();

        $failing = new PointGrants(new class($this->app()->getContainer()->make(Dispatcher::class), $this->app()->getContainer()->make(Queue::class), $this->app()->getContainer()->make(SettingsRepositoryInterface::class)) extends Gamification {
            public function refreshPoints(User $user): void
            {
                throw new RuntimeException('The recount failed.');
            }
        });

        foreach (['grant' => [[10], 12], 'revoke' => [[], 2]] as $method => [$arguments, $points]) {
            $call = fn (PointGrants $grants) => $grants->$method($this->user(self::AUTHOR), 'onramp', 'step:1', ...$arguments);

            try {
                $call($failing);
                $this->fail("A failed $method went unnoticed.");
            } catch (RuntimeException $e) {
                // PHPUnit's own failures are RuntimeExceptions too.
                $this->assertSame('The recount failed.', $e->getMessage());
            }

            $this->assertTrue($call($this->grants()), $method);
            $this->assertSame($points, $this->points(self::AUTHOR));
        }
    }

    #[Test]
    public function granting_leaves_the_callers_unsaved_changes_alone()
    {
        $this->boot();

        $author = $this->user(self::AUTHOR);
        $author->username = 'unsaved';

        $this->grants()->grant($author, 'onramp', 'step:1', 10);

        $this->assertSame('normal', $this->user(self::AUTHOR)->username);
        $this->assertSame(12, $author->votes);
        $this->assertSame(['username'], array_keys($author->getDirty()));
    }

    #[Test]
    public function granted_points_do_not_count_towards_the_leaderboard_score()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::BYSTANDER), 'onramp', 'step:1', 50);

        $response = $this->send($this->request('GET', '/api/leaderboard-entries', ['authenticatedAs' => 1])
            ->withQueryParams(['filter' => ['metric' => 'votes', 'period' => 'all'], 'include' => 'user']));

        $entries = json_decode($response->getBody()->getContents(), true)['data'];

        $this->assertSame([[(string) self::AUTHOR, 2]], array_map(fn (array $entry) => [$entry['relationships']['user']['data']['id'], $entry['attributes']['score']], $entries));
    }

    #[Test]
    public function a_grant_of_zero_points_is_refused()
    {
        $this->boot();

        try {
            $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 0);
            $this->fail('A zero-point grant was accepted.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0, $this->grantRows());
    }

    #[Test]
    public function a_guest_or_unsaved_user_is_refused()
    {
        $this->boot();

        foreach ([new User(), new Guest()] as $user) {
            foreach ([
                fn () => $this->grants()->grant($user, 'onramp', 'step:1', 10),
                fn () => $this->grants()->revoke($user, 'onramp', 'step:1'),
            ] as $call) {
                try {
                    $call();
                    $this->fail(get_class($user).' was accepted.');
                } catch (InvalidArgumentException) {
                }
            }
        }

        $this->assertSame(0, $this->database()->table('gamification_point_grants')->count());
    }

    #[Test]
    public function deleting_a_voted_post_keeps_the_grant()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);
        $this->assertSame(12, $this->points(self::AUTHOR));

        $response = $this->send($this->request('DELETE', '/api/posts/2', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(1, $this->grantRows());

        $this->assertSame(10, $this->points(self::AUTHOR), 'the votes went with the post, the grant stayed');
    }

    #[Test]
    public function deleting_a_member_deletes_their_grants()
    {
        $this->boot();

        $this->grants()->grant($this->user(self::AUTHOR), 'onramp', 'step:1', 10);
        $this->grants()->grant($this->user(self::BYSTANDER), 'onramp', 'step:1', 7);

        $response = $this->send($this->request('DELETE', '/api/users/'.self::AUTHOR, ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(0, $this->grantRows());
        $this->assertSame(1, $this->grantRows(self::BYSTANDER), "nobody else's");
    }

    #[Test]
    public function an_oversized_source_or_reason_is_refused_rather_than_truncated()
    {
        $this->boot();

        $longSource = str_repeat('s', PointGrants::SOURCE_LENGTH + 1);
        $longReason = str_repeat('r', PointGrants::REASON_LENGTH + 1);

        foreach ([
            'grant, reason'  => fn () => $this->grants()->grant($this->user(self::AUTHOR), 'onramp', $longReason, 10),
            'grant, source'  => fn () => $this->grants()->grant($this->user(self::AUTHOR), $longSource, 'step:1', 10),
            'revoke, reason' => fn () => $this->grants()->revoke($this->user(self::AUTHOR), 'onramp', $longReason),
            'revoke, source' => fn () => $this->grants()->revoke($this->user(self::AUTHOR), $longSource, 'step:1'),
        ] as $case => $call) {
            try {
                $call();
                $this->fail("An over-long value was accepted ($case).");
            } catch (InvalidArgumentException) {
            }
        }

        $source = str_repeat('é', PointGrants::SOURCE_LENGTH);
        $reason = str_repeat('é', PointGrants::REASON_LENGTH);
        $this->assertTrue($this->grants()->grant($this->user(self::AUTHOR), $source, $reason, 1));
        $this->assertSame(1, $this->grantRows());
        $this->assertTrue($this->grants()->revoke($this->user(self::AUTHOR), $source, $reason));
    }
}
