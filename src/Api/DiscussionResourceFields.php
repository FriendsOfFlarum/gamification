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

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\User\User;
use FoF\Gamification\TagGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class DiscussionResourceFields
{
    /**
     * The first post of each discussion looked up so far, or false for one without any the actor may see.
     *
     * @var \WeakMap<Discussion, mixed>
     */
    private \WeakMap $firstPosts;

    /**
     * Discussions whose first post is still to be looked up.
     *
     * @var \WeakMap<Discussion, true>
     */
    private \WeakMap $pending;

    public function __construct(
        protected TagGate $tags
    ) {
        $this->firstPosts = new \WeakMap();
        $this->pending = new \WeakMap();
    }

    /**
     * Whether the actor may see this discussion's vote tally.
     *
     * These two fields ask the Discussion ability directly rather than going
     * through the post policy, so they would otherwise bypass the tag gate and
     * expose a tally on a tag where gamification is switched off.
     */
    private function seesVotes(Discussion $discussion, Context $context): bool
    {
        return $this->tags->allows($discussion)
            && $context->getActor()->can('canSeeVotes', $discussion);
    }

    /**
     * Calls $then with the discussion's first post, if it has one the actor may see.
     *
     * One that isn't loaded is deferred. The serializer resolves deferred values one level of includes
     * at a time, so all the discussions on a level share one lookup.
     *
     * @return mixed $then's result, or a Closure the serializer resolves to it
     */
    private function withFirstPost(Discussion $discussion, Context $context, \Closure $then): mixed
    {
        if (!isset($this->firstPosts[$discussion])) {
            if (!$this->tags->allows($discussion)) {
                $this->firstPosts[$discussion] = false;
            } elseif ($discussion->relationLoaded('firstPost') && $discussion->firstPost) {
                $this->remember($discussion, $discussion->firstPost);
            } else {
                $this->pending[$discussion] = true;

                return function () use ($discussion, $context, $then) {
                    if (!isset($this->firstPosts[$discussion])) {
                        $this->resolvePending($context->getActor());
                    }

                    return $then($this->firstPosts[$discussion] ?: null);
                };
            }
        }

        return $then($this->firstPosts[$discussion] ?: null);
    }

    private function remember(Discussion $discussion, Post $post): void
    {
        // The post policies read it, which would otherwise query for the discussion being serialized.
        $post->setRelation('discussion', $discussion);

        $this->firstPosts[$discussion] = $post;
    }

    /**
     * The posts found aren't set as the discussions' firstPost relation, which has to keep saying what
     * first_post_id says.
     */
    private function resolvePending(User $actor): void
    {
        $discussions = new Collection();

        foreach ($this->pending as $discussion => $_) {
            $discussions->push($discussion);
        }

        $this->pending = new \WeakMap();

        $posts = $this->findFirstPosts($discussions, $actor);
        $byDiscussion = $posts->where('number', 1)->keyBy('discussion_id');

        foreach ($discussions as $discussion) {
            $this->firstPosts[$discussion] = false;

            if ($post = $posts->get($discussion->first_post_id) ?? $byDiscussion->get($discussion->id)) {
                $this->remember($discussion, $post);
            }
        }
    }

    /**
     * By first_post_id, or where that doesn't resolve (an import that never set it, or a post deleted
     * or renumbered since), by post number. Each comes with the actor's own vote.
     *
     * @param Collection<int, Discussion> $discussions
     *
     * @return Collection<int, Post> keyed by id
     */
    private function findFirstPosts(Collection $discussions, User $actor): Collection
    {
        $ids = $discussions->pluck('first_post_id')->filter();

        return Post::query()
            ->with(['actualvotes' => fn ($query) => $query->where('user_id', $actor->id)])
            ->whereVisibleTo($actor)
            ->where(function (Builder $query) use ($discussions, $ids) {
                $query->where(fn (Builder $query) => $query->whereIn('discussion_id', $discussions->modelKeys())->where('number', 1));

                // Laravel writes an empty list as `0 = 1`, which keeps SQLite from using an index for either side.
                if ($ids->isNotEmpty()) {
                    $query->orWhereIn('id', $ids);
                }
            })
            ->get()
            ->keyBy('id');
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('hasUpvoted')
                ->visible($hasVoteState = fn (Discussion $discussion, Context $context) => !$context->getActor()->isGuest()
                    && $context->getActor()->exists
                    && $this->tags->allows($discussion))
                ->get(fn (Discussion $discussion, Context $context) => $this->withFirstPost(
                    $discussion,
                    $context,
                    /** @phpstan-ignore-next-line */
                    fn (?Post $post) => $post?->actualvotes->firstWhere('user_id', $context->getActor()->id)?->isUpvote() ?? false
                )),
            Schema\Boolean::make('hasDownvoted')
                ->visible($hasVoteState)
                ->get(fn (Discussion $discussion, Context $context) => $this->withFirstPost(
                    $discussion,
                    $context,
                    /** @phpstan-ignore-next-line */
                    fn (?Post $post) => $post?->actualvotes->firstWhere('user_id', $context->getActor()->id)?->isDownvote() ?? false
                )),
            Schema\Number::make('votes')
                ->visible(fn (Discussion $discussion, Context $context) => $this->seesVotes($discussion, $context))
                ->get(fn (Discussion $discussion) => $discussion->votes),
            Schema\Boolean::make('seeVotes')
                ->get(fn (Discussion $discussion, Context $context) => $this->seesVotes($discussion, $context)),
            Schema\Boolean::make('canVote')
                // The discussion first: an actor who can't vote on it, as a guest normally can't, needs no lookup.
                ->get(fn (Discussion $discussion, Context $context) => $context->getActor()->can('votePosts', $discussion)
                    ? $this->withFirstPost($discussion, $context, fn (?Post $post) => $post && $context->getActor()->can('vote', $post))
                    : false),
        ];
    }
}
