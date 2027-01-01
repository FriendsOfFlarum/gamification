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
use Flarum\Testing\integration\TestCase;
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
}
