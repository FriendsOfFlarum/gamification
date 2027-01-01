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

use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Gdpr\Data\Posts;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Mcp\Capability\CapabilityRegistry;
use Flarum\Realtime\Push\RealtimeRegistry;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Data\Votes;
use FoF\Gamification\EnabledTags;
use FoF\Gamification\Events\PostWasVoted;
use FoF\Gamification\PointGrants;
use FoF\Gamification\Tests\EnhancedTestCase;
use FoF\Gamification\Vote;
use PHPUnit\Framework\Attributes\Test;

class IntegrationsTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;
    use InteractsWithAuditLog;
    use InteractsWithGdpr;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();
        $this->prepareGamifiedDiscussion();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    private function saveRank(string $method, string $path, array $attributes = []): int
    {
        return $this->send($this->request($method, $path, [
            'authenticatedAs' => 1,
            'json'            => ['data' => ['type' => 'ranks', 'attributes' => $attributes]],
        ]))->getStatusCode();
    }

    #[Test]
    public function votes_are_broadcast_with_the_voter_as_actor(): void
    {
        $this->extension('flarum-realtime');

        $broadcasts = array_values(array_filter(
            $this->app()->getContainer()->make(RealtimeRegistry::class)->getModelEvents(),
            fn (array $registration) => in_array(PostWasVoted::class, $registration['events'], true)
        ));

        $this->assertCount(1, $broadcasts);
        $this->assertSame('voteMutation', $broadcasts[0]['eventName']);

        $this->vote(self::VOTER, 'up');
        $event = new PostWasVoted(Vote::query()->firstOrFail());

        $this->assertSame(1, ($broadcasts[0]['getModel'])($event)->id);
        $this->assertSame(self::VOTER, ($broadcasts[0]['getActor'])($event)->id);
    }

    #[Test]
    public function rank_changes_are_audited(): void
    {
        $this->extension('flarum-audit');

        $this->assertSame(201, $this->saveRank('POST', '/api/ranks', ['points' => 10, 'name' => 'Legend', 'color' => '#ff0000']));
        $id = (int) $this->database()->table('ranks')->where('name', 'Legend')->value('id');

        $this->assertSame(200, $this->saveRank('PATCH', "/api/ranks/$id", ['points' => 20]));
        $this->assertSame(204, $this->saveRank('DELETE', "/api/ranks/$id"));

        $this->assertLogExists('fof-gamification.rank_created', ['rank_id' => $id, 'rank' => 'Legend', 'points' => 10]);
        $this->assertLogExists('fof-gamification.rank_updated', [
            'rank_id' => $id, 'rank' => 'Legend', 'key' => 'points', 'old_value' => 10, 'new_value' => 20,
        ]);
        $this->assertLogExists('fof-gamification.rank_deleted', ['rank_id' => $id, 'rank' => 'Legend']);
    }

    #[Test]
    public function a_members_votes_are_exported_kept_when_anonymised_and_removed_when_deleted(): void
    {
        $this->extension('flarum-gdpr');

        $this->vote(self::VOTER, 'up');

        $type = $this->gdprDataType(Votes::class, self::VOTER);

        $exported = json_decode($type->export()[0]['gamification/votes.json'], true);
        $this->assertCount(1, $exported);
        $this->assertSame(1, $exported[0]['post_id']);
        $this->assertSame('up', $exported[0]['vote']);

        $voter = User::query()->findOrFail(self::VOTER);
        $this->app()->getContainer()->make(PointGrants::class)->grant($voter, 'quests', 'quest:42', 10);

        $files = array_merge(...$type->export());
        $this->assertSame(
            ['source' => 'quests', 'reason' => 'quest:42', 'points' => 10],
            array_diff_key(json_decode($files['gamification/granted-points.json'], true)[0], ['granted_at' => null])
        );

        $type->anonymize();
        $this->assertSame(1, $this->database()->table('post_votes')->count());
        $this->assertSame(1, $this->database()->table('gamification_point_grants')->count());

        $this->assertContains('last_vote_time', $this->app()->getContainer()->make(DataProcessor::class)->getPiiKeysForSerialization());

        foreach ([$type::exportDescription(), $type::anonymizeDescription(), $type::deleteDescription()] as $description) {
            $this->assertStringNotContainsString('flarum-gdpr.', $description);
        }
    }

    #[Test]
    public function assistants_are_told_what_the_resources_are(): void
    {
        $this->extension('flarum-oauth-provider', 'flarum-mcp');

        $registry = $this->app()->getContainer()->make(CapabilityRegistry::class);

        $this->assertNotEmpty($registry->description('ranks'));
        $this->assertNotEmpty($registry->description('leaderboard-entries'));
    }

    #[Test]
    public function erasing_a_voter_recounts_what_they_voted_on(): void
    {
        $this->extension('flarum-gdpr');

        $this->vote(self::VOTER, 'up');
        $this->assertSame(1, $this->points(self::AUTHOR));

        $exported = $this->gdprDataType(Votes::class, self::AUTHOR)->export();
        $this->assertSame([['name' => 'Rookie', 'points' => 1]], json_decode($exported[0]['gamification/ranks.json'], true));

        $this->erase(self::VOTER);

        $this->assertSame(0, $this->points(self::AUTHOR));
        $this->assertSame([], $this->rankIds(self::AUTHOR));
        $this->assertSame(0, (int) $this->database()->table('discussions')->where('id', 1)->value('votes'));
    }

    #[Test]
    public function converting_likes_is_audited_and_happens_once(): void
    {
        $this->extension('flarum-audit', 'flarum-likes');

        $convert = fn (): int => $this->send($this->request('POST', '/api/fof/gamification/convert', ['authenticatedAs' => 1]))->getStatusCode();

        $this->assertSame(204, $convert());
        $this->assertSame(1, $this->database()->table('audit_log')->where('action', 'fof-gamification.likes_converted')->count());
        $this->assertSame('0', (string) $this->database()->table('settings')->where('key', 'fof-gamification.convertedLikes')->value('value'));

        $this->database()->table('post_likes')->insert(['post_id' => 1, 'user_id' => self::VOTER]);
        $this->assertSame(204, $convert());
        $this->assertSame(0, $this->database()->table('post_votes')->count());
    }

    #[Test]
    public function resetting_the_settings_gives_the_tags_a_new_forum_would_have(): void
    {
        $response = $this->send($this->request('DELETE', '/api/settings', [
            'authenticatedAs' => 1,
            'json'            => ['extensionId' => 'fof-gamification', 'keys' => [EnabledTags::SETTING]],
        ]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(
            [(string) self::GAMIFIED_TAG, (string) self::PLAIN_TAG],
            json_decode($this->database()->table('settings')->where('key', EnabledTags::SETTING)->value('value'), true)
        );
    }

    #[Test]
    public function erasing_who_started_a_discussion_recounts_it_from_the_post_that_is_first_then(): void
    {
        $this->extension('flarum-gdpr');

        $this->vote(self::VOTER, 'up');
        $this->database()->table('posts')->where('id', 2)->update(['user_id' => self::VOTER]);

        $this->erase(self::AUTHOR);

        $discussion = $this->database()->table('discussions')->find(1);
        $this->assertSame(2, (int) $discussion->first_post_id);
        $this->assertSame(0, (int) $discussion->votes);
        $this->assertSame(0.0, (float) $discussion->trending);
        $this->assertSame(0, $this->database()->table('rank_users')->count());
    }

    #[Test]
    public function erasing_an_unvoted_first_post_counts_the_votes_of_the_next_one(): void
    {
        $this->extension('flarum-gdpr');
        $this->app();
        $this->database()->table('posts')->where('id', 2)->update(['user_id' => self::VOTER]);
        $this->database()->table('post_votes')->insert(['post_id' => 2, 'user_id' => 1, 'value' => 1]);

        $this->erase(self::AUTHOR);

        $discussion = $this->database()->table('discussions')->find(1);
        $this->assertSame(2, (int) $discussion->first_post_id);
        $this->assertSame(1, (int) $discussion->votes);
    }

    private function erase(int $userId): void
    {
        foreach ([Votes::class, Posts::class, \Flarum\Gdpr\Data\User::class] as $type) {
            $this->gdprDataType($type, $userId)->delete();
        }
    }
}
