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
}
