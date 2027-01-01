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
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Mcp\Capability\CapabilityRegistry;
use Flarum\Realtime\Push\RealtimeRegistry;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use FoF\Gamification\Data\Votes;
use FoF\Gamification\Events\PostWasVoted;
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

        $type->anonymize();
        $this->assertSame(1, $this->database()->table('post_votes')->count());

        $type->delete();
        $this->assertSame(0, $this->database()->table('post_votes')->count());
        $this->assertNull($type->export());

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
}
