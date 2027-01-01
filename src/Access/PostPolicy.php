<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Access;

use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Gamification\TagGate;

class PostPolicy extends AbstractPolicy
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected TagGate $tags
    ) {
    }

    private function isFirstPostOnlyMode(): bool
    {
        return $this->settings->get('fof-gamification.firstPostOnly');
    }

    private function voteForSelfEnabled(): bool
    {
        return $this->settings->get('fof-gamification.allowSelfVotes');
    }

    public function vote(User $actor, Post $post): string|bool|null
    {
        if ($actor->id === $post->user_id && !$this->voteForSelfEnabled()) {
            return $this->deny();
        }

        return $this->allowsVotes($actor, $post);
    }

    /**
     * Whether the actor could vote on the post were it somebody else's.
     */
    public function allowsVotes(User $actor, Post $post): bool
    {
        // Availability first, and deliberately before any permission check:
        // this gate applies to admins too, who bypass permissions entirely.
        return $this->tags->allowsPost($post)
            && ($post->number === 1 || !$this->isFirstPostOnlyMode())
            && $actor->can('votePosts', $post->discussion);
    }

    public function canSeeVotes(User $actor, Post $post): string|bool|null
    {
        // Availability first, and deliberately before any permission check:
        // this gate applies to admins too, who bypass permissions entirely.
        if (!$this->tags->allowsPost($post)) {
            return $this->deny();
        }

        if ($post->number !== 1 && $this->isFirstPostOnlyMode()) {
            return $this->deny();
        }

        return $actor->can('canSeeVotes', $post->discussion);
    }

    public function canSeeVoters(User $actor, Post $post): string|bool|null
    {
        // Availability first, and deliberately before any permission check:
        // this gate applies to admins too, who bypass permissions entirely.
        if (!$this->tags->allowsPost($post)) {
            return $this->deny();
        }

        if ($post->number !== 1 && $this->isFirstPostOnlyMode()) {
            return $this->deny();
        }

        return $actor->can('canSeeVoters', $post->discussion);
    }
}
