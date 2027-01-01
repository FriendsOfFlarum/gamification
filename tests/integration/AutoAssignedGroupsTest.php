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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Jobs\AutoAssignUserGroups;
use FoF\Gamification\Jobs\RecountPoints;
use FoF\Gamification\Tests\EnhancedTestCase;
use PHPUnit\Framework\Attributes\Test;

class AutoAssignedGroupsTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;

    private const REWARD_GROUP = 50;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareGamifiedDiscussion();

        $this->prepareDatabase([
            Group::class => [
                ['id' => self::REWARD_GROUP, 'name_singular' => 'Regular', 'name_plural' => 'Regulars'],
            ],
        ]);
    }

    /**
     * @return int[]
     */
    private function groupIds(): array
    {
        return $this->database()->table('group_user')->where('user_id', self::AUTHOR)
            ->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function a_member_joins_the_group_on_reaching_its_points_and_leaves_it_below_them(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 1],
        ]));

        $this->assertSame(200, $this->vote(self::VOTER, 'up'));
        $this->assertSame([self::REWARD_GROUP], $this->groupIds());

        $this->assertSame(200, $this->vote(self::VOTER, null));
        $this->assertSame([], $this->groupIds());
    }

    #[Test]
    public function a_rule_for_a_deleted_group_does_not_break_voting(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([
            ['groupId' => 999, 'minPoints' => 1],
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 1],
        ]));

        $this->assertSame(200, $this->vote(self::VOTER, 'up'));
        $this->assertSame([self::REWARD_GROUP], $this->groupIds());
    }

    private function assign(): void
    {
        $this->app()->getContainer()->call([new AutoAssignUserGroups(User::query()->findOrFail(self::AUTHOR)), 'handle']);
    }

    #[Test]
    public function several_rules_for_one_group_give_the_same_answer_every_time(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 0, 'maxPoints' => 5],
            ['groupId' => self::REWARD_GROUP, 'minPoints' => 100],
        ]));

        $this->assign();
        $this->assertSame([self::REWARD_GROUP], $this->groupIds());

        $this->assign();
        $this->assertSame([self::REWARD_GROUP], $this->groupIds());
    }

    #[Test]
    public function a_rule_may_have_only_a_maximum(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([
            ['groupId' => self::REWARD_GROUP, 'maxPoints' => 0],
        ]));

        $this->assign();
        $this->assertSame([self::REWARD_GROUP], $this->groupIds());

        $this->vote(self::VOTER, 'up');
        $this->assertSame([], $this->groupIds());
    }

    #[Test]
    public function a_rule_without_points_empties_its_group(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([['groupId' => self::REWARD_GROUP]]));
        $this->app();
        $this->database()->table('group_user')->insert(['group_id' => self::REWARD_GROUP, 'user_id' => self::AUTHOR]);

        $this->assign();
        $this->assertSame([], $this->groupIds());
    }

    #[Test]
    public function a_recount_run_again_still_corrects_the_groups(): void
    {
        $this->setting('fof-gamification.autoAssignedGroups', json_encode([['groupId' => self::REWARD_GROUP, 'minPoints' => 1]]));
        $this->app();
        // As a worker leaves it when it stops after saving the points.
        $this->database()->table('group_user')->insert(['group_id' => self::REWARD_GROUP, 'user_id' => self::AUTHOR]);

        $this->app()->getContainer()->call([new RecountPoints([self::AUTHOR]), 'handle']);

        $this->assertSame([], $this->groupIds());
    }
}
