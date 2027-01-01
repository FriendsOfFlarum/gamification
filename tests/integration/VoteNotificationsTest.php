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

use Flarum\Extend;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\SafeSubstitution;
use Flarum\Notification\NotificationMailer;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Jobs\VoteNotificationsJob;
use FoF\Gamification\Notification\VoteBlueprint;
use FoF\Gamification\Tests\EnhancedTestCase;
use FoF\Gamification\Vote;
use Illuminate\Contracts\Mail\Mailer;
use PHPUnit\Framework\Attributes\Test;

class VoteNotificationsTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;
    use GamifiedDiscussion;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareGamifiedDiscussion();
    }

    private function voteNotifications(): int
    {
        return $this->database()->table('notifications')->where('type', 'vote')->where('user_id', self::AUTHOR)->count();
    }

    #[Test]
    public function the_author_is_told_about_a_vote_until_it_is_taken_back(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->assertSame(1, $this->voteNotifications());

        $this->vote(self::VOTER, null);
        $this->assertSame(0, $this->voteNotifications());
    }

    #[Test]
    public function the_email_renders(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->database()->table('discussions')->where('id', 1)->update(['title' => 'Is 1 <b>2</b>?']);

        $container = $this->app()->getContainer();
        $blueprint = new VoteBlueprint(Vote::query()->firstOrFail());

        $this->assertStringContainsString('voter', $blueprint->getEmailSubject($container->make(TranslatorInterface::class)));

        $sent = [];
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('send')->willReturnCallback(function ($views, array $data) use (&$sent, $container) {
            foreach ($views as $type => $view) {
                $sent[$type] = SafeSubstitution::restore($container->make('view')->make($view, $data)->render(), $type === 'html');
            }
        });

        $container->make(NotificationMailer::class, ['mailer' => $mailer])
            ->send($blueprint, User::query()->findOrFail(self::AUTHOR));

        foreach (['text', 'html'] as $type) {
            $this->assertStringContainsString('voter', $sent[$type]);
            $this->assertStringContainsString('/d/1', $sent[$type]);
            $this->assertStringNotContainsString('fof-gamification.email', $sent[$type]);
        }

        $this->assertStringNotContainsString('<b>2</b>', $sent['html']);
    }

    #[Test]
    public function a_queued_job_copes_with_a_voter_who_is_gone(): void
    {
        $this->vote(self::VOTER, 'up');

        $vote = Vote::query()->firstOrFail();
        $vote->setRelation('user', null);

        $this->app()->getContainer()->call([$job = new VoteNotificationsJob($vote), 'handle']);

        $this->assertTrue($job->deleteWhenMissingModels);
        $this->assertSame(1, $this->voteNotifications());
    }

    #[Test]
    public function the_author_is_not_told_about_votes_on_a_post_they_can_no_longer_see(): void
    {
        $this->app();
        $this->database()->table('post_votes')->insert(['post_id' => 1, 'user_id' => self::VOTER, 'value' => 1]);
        $this->database()->table('discussions')->where('id', 1)->update(['is_private' => 1]);

        $this->app()->getContainer()->call([new VoteNotificationsJob(Vote::query()->firstOrFail()), 'handle']);

        $this->assertSame(0, $this->voteNotifications());
    }

    #[Test]
    public function a_changed_vote_withdraws_the_notification_once_the_author_may_not_see_the_post(): void
    {
        $this->vote(self::VOTER, 'up');
        $this->assertSame(1, $this->voteNotifications());

        $this->database()->table('discussions')->where('id', 1)->update(['is_private' => 1]);
        $this->database()->table('post_votes')->update(['value' => -1]);
        $this->app()->getContainer()->call([new VoteNotificationsJob(Vote::query()->firstOrFail()), 'handle']);

        $this->assertSame(0, $this->voteNotifications());
    }

    #[Test]
    public function the_author_is_not_told_about_a_voter_they_may_not_see(): void
    {
        $this->extend((new Extend\ModelVisibility(User::class))->scope(fn ($actor, $query) => $query->where('users.id', '!=', self::VOTER)));

        $this->vote(self::VOTER, 'up');

        $this->assertSame(0, $this->voteNotifications());
    }
}
