<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Api\Resource;

use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Api\Resource\Contracts\Countable;
use Flarum\Api\Resource\Contracts\Listable;
use Flarum\Api\Resource\Contracts\Paginatable;
use Flarum\Api\Schema;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use FoF\Gamification\Leaderboard\MetricRegistry;
use FoF\Gamification\Leaderboard\Period;
use FoF\Gamification\LeaderboardEligibility;
use Illuminate\Support\Collection;
use Tobyz\JsonApiServer\Context as OriginalContext;
use Tobyz\JsonApiServer\Pagination\OffsetPagination;
use Tobyz\JsonApiServer\Schema\CustomFilter;

/**
 * A ranked leaderboard.
 *
 * Entries are computed rather than stored, so this is not a database resource:
 * there is no leaderboard table, and the same people come back in a different
 * order — with different scores — depending on the metric and period asked
 * for. The user is a relationship so the client gets avatars and display names
 * through the ordinary include, and the entry carries only what is true of
 * that person *in this ranking*: their position and their score.
 */
class LeaderboardResource extends AbstractResource implements Listable, Countable, Paginatable
{
    public function __construct(
        protected MetricRegistry $metrics,
        protected SettingsRepositoryInterface $settings,
        protected LeaderboardEligibility $eligibility
    ) {
    }

    public function type(): string
    {
        return 'leaderboard-entries';
    }

    public function getId(object $model, OriginalContext $context): string
    {
        // There is no stored row to take an id from, so it is composed — and
        // it has to name the ranking, not just the place in it. A bare
        // position means entry "11" of the yearly board and entry "11" of the
        // monthly one are the same record to a client store that caches by
        // type and id, so switching metric or period hands back whichever was
        // fetched first and the new figures never appear.
        return implode(':', [$model->metric, $model->period, $model->position]);
    }

    public function endpoints(): array
    {
        return [
            // The route is `/api/{type}`; core prefixes the resource type
            // itself, so there is no path to declare here.
            Endpoint\Index::make()
                ->defaultInclude(['user'])
                ->paginate(10, 50)
                // Where the viewer stands. No page of entries can express it:
                // somebody in 87th place never appears in the top twenty, and
                // their own position is what they opened the page to find.
                // Always present, so the client can tell "not ranked" from
                // "not asked".
                ->meta([
                    Schema\Arr::make('standing')
                        ->get(fn (OriginalContext $context) => $this->standingFor($context)),

                    // Who is worth calling out beyond the top three. Document
                    // meta rather than entries: these describe the board, not
                    // any one row, and the people named are usually not on the
                    // page being shown.
                    Schema\Arr::make('highlights')
                        ->get(fn (OriginalContext $context) => $this->highlightsFor($context)),
                ]),
        ];
    }

    /**
     * @return array{position: int, score: int}|null
     */
    private function standingFor(OriginalContext $context): ?array
    {
        $filter = $context->request->getQueryParams()['filter'] ?? [];

        $metric = $this->metrics->get((string) ($filter['metric'] ?? '')) ?? $this->metrics->default();

        if ($metric === null) {
            return null;
        }

        return $this->metrics->standingFor(
            $metric,
            Period::fromRequest($filter['period'] ?? null, Period::configured($this->settings)),
            $context->getActor()->id
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function highlightsFor(OriginalContext $context): array
    {
        $filter = $context->request->getQueryParams()['filter'] ?? [];

        $metric = $this->metrics->get((string) ($filter['metric'] ?? '')) ?? $this->metrics->default();

        if ($metric === null) {
            return [];
        }

        $period = Period::fromRequest($filter['period'] ?? null, Period::configured($this->settings));

        $highlights = $this->metrics->highlightsFor($metric, $period);

        if ($highlights === []) {
            return [];
        }

        $users = $this->users(array_column($highlights, 'userId'), $context);

        $resolved = [];

        foreach ($highlights as $key => $highlight) {
            $user = $users->get($highlight['userId']);

            if ($user === null) {
                continue;
            }

            $resolved[$key] = $highlight + [
                'username'    => $user->username,
                'displayName' => $user->display_name,
                'avatarUrl'   => $user->avatar_url,
                'slug'        => $user->slug ?? $user->username,
            ];
        }

        return $resolved;
    }

    public function fields(): array
    {
        return [
            Schema\Number::make('position'),
            Schema\Number::make('score'),

            // Places gained since the previous window, or the string "new"
            // for somebody who was not on the board at all last time. Null
            // only for all-time, which has no previous window.
            Schema\Str::make('movement')
                ->nullable()
                ->get(fn (object $entry) => $entry->movement === null ? null : (string) $entry->movement),

            Schema\Relationship\ToOne::make('user')
                ->type('users')
                ->includable()
                ->get(fn (object $entry) => $entry->user),
        ];
    }

    public function filters(): array
    {
        // Not filters in the narrowing sense — they choose which ranking is
        // computed, so the same person comes back with a different score and
        // position. They live here because JSON:API reserves the top-level
        // query namespace, and `filter` is the only place a resource may put
        // parameters of its own.
        //
        // Both rebuild the query rather than constrain it, and either may
        // arrive first, so each re-reads the other from the request.
        return [
            CustomFilter::make('metric', function (object $query, string|array $value, OriginalContext $context) {
                $this->rebuild($query, $context);
            }),
            CustomFilter::make('period', function (object $query, string|array $value, OriginalContext $context) {
                $this->rebuild($query, $context);
            }),
        ];
    }

    /**
     * Put the metric and period named on the request on the descriptor.
     */
    private function rebuild(object $query, OriginalContext $context): void
    {
        $filter = $context->request->getQueryParams()['filter'] ?? [];

        // An unrecognised metric falls back rather than erroring: the value
        // comes off a query string, so it may be a stale link, or a metric
        // whose extension has since been disabled.
        $metric = $this->metrics->get((string) ($filter['metric'] ?? '')) ?? $this->metrics->default();

        $query->metric = $metric;
        $query->period = Period::fromRequest($filter['period'] ?? null, Period::configured($this->settings));
    }

    public function sorts(): array
    {
        // The order is the whole point of a ranking, so it is not the client's
        // to change.
        return [];
    }

    public function resolveSorts(): array
    {
        return [];
    }

    /**
     * Describes the ranking being asked for.
     */
    public function query(OriginalContext $context): object
    {
        $actor = $context->getActor();

        if ($actor->cannot('fof.gamification.viewRankingPage')) {
            throw new PermissionDeniedException();
        }

        // Starts as the default ranking; the metric and period filters swap in
        // another if the request named one.
        $descriptor = (object) ['metric' => null, 'period' => Period::configured($this->settings)];

        $this->rebuild($descriptor, $context);

        return $descriptor;
    }

    /**
     * The framework hands us the page it wants; record it so results() can
     * both fetch that slice and number the entries from it.
     */
    public function paginate(object $query, OffsetPagination $pagination): void
    {
        $query->limit = $pagination->limit;
        $query->offset = $pagination->offset;
    }

    public function results(object $query, OriginalContext $context): iterable
    {
        if ($query->metric === null) {
            return [];
        }

        $offset = $query->offset ?? 0;
        $limit = $query->limit;

        $scores = array_slice($this->metrics->ranking($query->metric, $query->period), $offset, $limit, true);

        $movement = $this->metrics->movementFor($query->metric, $query->period);
        $users = $this->users(array_keys($scores), $context);

        $entries = [];
        $position = $offset;

        foreach ($scores as $userId => $score) {
            $position++;
            $user = $users->get($userId);

            if ($user === null) {
                continue;
            }

            $entries[] = (object) [
                // Carried so the entry can identify which ranking it belongs
                // to; see getId().
                'metric'   => $query->metric->key(),
                'period'   => $query->period->value,
                'position' => $position,
                'score'    => $score,
                'movement' => $movement[$userId] ?? null,
                'user'     => $user,
            ];
        }

        return $entries;
    }

    public function count(object $query, OriginalContext $context): ?int
    {
        return $query->metric === null ? 0 : count($this->metrics->ranking($query->metric, $query->period));
    }

    /**
     * Checks again who may be ranked: somebody suspended or anonymised since the ranking was cached leaves at once.
     *
     * @param int[] $ids
     *
     * @return Collection<int, User>
     */
    private function users(array $ids, OriginalContext $context): Collection
    {
        return User::query()
            ->whereVisibleTo($context->getActor())
            ->tap($this->eligibility->constrain(...))
            // Serializing a user reads its groups.
            ->with('groups')
            ->whereIn('users.id', $ids)
            ->get()
            ->keyBy('id');
    }
}
