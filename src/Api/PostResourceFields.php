<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Api;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Post\Exception\FloodingException;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Gamification\Events\PostWasVoted;
use FoF\Gamification\Gamification;
use FoF\Gamification\Vote;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;

class PostResourceFields
{
    /** @var array<int, array<int, Post>> posts waiting for the actor's vote on them, by actor and object id */
    protected array $pending = [];

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Gamification $gamification,
        protected Dispatcher $events,
    ) {
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('hasUpvoted')
                ->visible(function (Post $post, Context $context) {
                    return $context->getActor()->can('canSeeVotes', $post->discussion)
                        && $context->getActor()->can('canSeeVotes', $post);
                })
                ->get(fn (Post $post, Context $context) => $this->withOwnVote($post, $context, fn (?Vote $vote) => $vote?->isUpvote() ?? false)),
            Schema\Boolean::make('hasDownvoted')
                ->visible(function (Post $post, Context $context) {
                    return $context->getActor()->can('canSeeVotes', $post->discussion)
                        && $context->getActor()->can('canSeeVotes', $post);
                })
                ->get(fn (Post $post, Context $context) => $this->withOwnVote($post, $context, fn (?Vote $vote) => $vote?->isDownvote() ?? false)),
            Schema\Boolean::make('canSeeVotes')
                ->get(function (Post $post, Context $context) {
                    return $context->getActor()->can('canSeeVotes', $post->discussion)
                        && $context->getActor()->can('canSeeVotes', $post);
                }),
            Schema\Number::make('votes')
                ->sumRelation('actualvotes', 'value')
                ->visible(function (Post $post, Context $context) {
                    return $context->getActor()->can('canSeeVotes', $post->discussion)
                        && $context->getActor()->can('canSeeVotes', $post);
                }),
            Schema\Boolean::make('canVote')
                ->get(function (Post $post, Context $context) {
                    return $context->getActor()->can('vote', $post);
                }),
            Schema\Boolean::make('seeVoters')
                ->get($seesVoters = function (Post $post, Context $context) {
                    return $context->getActor()->can('canSeeVoters', $post->discussion)
                        && $context->getActor()->can('canSeeVoters', $post);
                }),

            Schema\Str::make('vote')
                ->hidden()
                ->description('Set to "up" or "down" to vote on the post as yourself, or null to take your vote back.')
                ->writable(function (Post $post, Context $context) {
                    return $context->updating()
                        && $context->getActor()->can('vote', $post);
                })
                ->in($this->settings->get('fof-gamification.upVotesOnly') ? ['up'] : ['up', 'down'])
                ->nullable()
                ->set(function (Post $post, ?string $value, Context $context) {
                    if ($this->settings->get('fof-gamification.rateLimit')) {
                        $this->assertNotFlooding($context->getActor());
                    }

                    $this->vote($post, $value, $context->getActor());
                }),

            // These name the people who voted, so they answer to the same
            // permission as the seeVoters flag above. Being includable is not
            // a permission of its own: without this, an actor refused the flag
            // could still ask for the relationship and be told who voted.
            Schema\Relationship\ToMany::make('upvotes')
                ->includable()
                ->type('users')
                ->visible($seesVoters),
            Schema\Relationship\ToMany::make('downvotes')
                ->includable()
                ->type('users')
                ->visible($seesVoters),
        ];
    }

    /**
     * Deferred for a post whose votes aren't loaded: the serializer resolves deferred values one level of
     * includes at a time, so all the posts on a level share one query.
     *
     * @return mixed $then's result, or a Closure the serializer resolves to it; null for a guest
     */
    protected function withOwnVote(Post $post, Context $context, \Closure $then): mixed
    {
        $actor = $context->getActor();

        if (!$actor->exists) {
            return null;
        }

        /** @phpstan-ignore-next-line */
        $resolve = fn () => $then($post->actualvotes->firstWhere('user_id', $actor->id));

        if ($post->relationLoaded('actualvotes')) {
            return $resolve();
        }

        $this->pending[$actor->id][spl_object_id($post)] = $post;

        return function () use ($post, $actor, $resolve) {
            if (!$post->relationLoaded('actualvotes')) {
                (new Collection($this->pending[$actor->id]))->loadMissing(['actualvotes' => fn ($query) => $query->where('user_id', $actor->id)]);
                unset($this->pending[$actor->id]);
            }

            return $resolve();
        };
    }

    public function vote(Post $post, ?string $voteValue, User $actor): void
    {
        $vote = Vote::build($post, $actor);

        $vote->value = match (true) {
            $voteValue === 'up'   => 1,
            $voteValue === 'down' => -1,
            default               => 0,
        };

        $vote->save();

        if ($post->user) {
            $this->gamification->refreshPoints($post->user);
        }

        if ($post->id === $post->discussion->first_post_id) {
            $this->gamification->refreshDiscussion($post->discussion);
        }

        $actor->last_vote_time = Carbon::now();
        $actor->save();

        $this->events->dispatch(
            new PostWasVoted($vote)
        );
    }

    public function assertNotFlooding(User $actor): void
    {
        if ($actor->last_vote_time !== null && Carbon::parse($actor->last_vote_time)->greaterThanOrEqualTo(Carbon::now()->subSeconds(10))) {
            throw new FloodingException();
        }
    }
}
