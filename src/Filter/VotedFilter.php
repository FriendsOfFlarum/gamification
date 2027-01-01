<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Filter;

use Flarum\Discussion\Discussion;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Gamification\TagGate;

/**
 * @implements FilterInterface<DatabaseSearchState>
 */
class VotedFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected TagGate $tags
    ) {
    }

    public function getFilterKey(): string
    {
        return 'voted';
    }

    public function filter(SearchState $state, array|string $value, bool $negate): void
    {
        $actor = $state->getActor();
        $votedIds = User::query()->whereVisibleTo($actor)->whereKey($this->asKey($value, new User()))->pluck('id')->all();
        $query = $state->getQuery();

        $query
            ->whereIn('posts.id', function ($query) use ($votedIds) {
                $query->select('post_id')
                    ->from('post_votes')
                    // A vote that was taken back keeps its row.
                    ->where('value', '!=', 0)
                    ->whereIn('user_id', $votedIds);
            }, 'and', $negate)
            ->when((bool) $this->settings->get('fof-gamification.firstPostOnly'), function ($query) {
                $query->where('posts.number', 1);
            });

        // Matching a post says who voted on it, so other people's votes only
        // count where the actor may see voters. Anyone can find their own.
        if ($negate || $actor->isGuest() || $votedIds !== [$actor->id]) {
            $query->whereIn('posts.discussion_id', Discussion::query()->whereVisibleTo($actor, 'canSeeVoters')->select('discussions.id'));

            $this->tags->constrainToEnabled($query, false);
        }
    }
}
