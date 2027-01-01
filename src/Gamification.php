<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification;

use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Gamification\Events\UserPointsUpdated;
use FoF\Gamification\Jobs\AutoAssignUserGroups;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Collection;

class Gamification
{
    public const CHUNK_SIZE = 200;

    public function __construct(
        protected Dispatcher $events,
        protected Queue $queue,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    /**
     * Reddit's "hot" ranking algorithm, from https://github.com/reddit/reddit.
     *
     * Scores a discussion by vote count decayed against its age, so that a
     * busy old thread does not outrank a lively new one.
     */
    public function trendingScore(Discussion $discussion): float
    {
        $votes = $discussion->votes;
        $seconds = strtotime($discussion->created_at) - 1134028003;

        return round(log10(max(abs($votes), 1)) + (($votes <=> 0) * $seconds) / 45000, 10);
    }

    public function calculateTrending(Discussion $discussion): void
    {
        $discussion->trending = $this->trendingScore($discussion);

        $discussion->save();
    }

    /**
     * Recount a member's points from the votes on their posts and the points other extensions
     * granted them, and bring their ranks and automatically assigned groups in step.
     */
    public function refreshPoints(User $user): void
    {
        $this->recountUsers(new Collection([$user]));
    }

    public function refreshDiscussion(Discussion $discussion): void
    {
        $this->recountDiscussions(new Collection([$discussion]));
    }

    /**
     * @param int[] $userIds
     * @param int[] $discussionIds
     */
    public function recount(array $userIds, array $discussionIds): void
    {
        foreach (array_chunk($userIds, self::CHUNK_SIZE) as $ids) {
            $this->recountUsers(User::query()->findMany($ids));
        }

        foreach (array_chunk($discussionIds, self::CHUNK_SIZE) as $ids) {
            $this->recountDiscussions(Discussion::query()->findMany($ids));
        }
    }

    /**
     * @param Collection<int, User> $users
     *
     * @return int how many had the wrong number of points
     */
    public function recountUsers(Collection $users): int
    {
        // Locked before counting, so that two recounts at once can't leave a member with the older total.
        $changed = User::query()->getConnection()->transaction(function () use ($users): Collection {
            $current = User::query()->whereKey($users->modelKeys())->orderBy('id')->lockForUpdate()->toBase()->pluck('votes', 'id');

            $points = Vote::query()
                ->join('posts', 'posts.id', '=', 'post_votes.post_id')
                ->whereIn('posts.user_id', $users->modelKeys())
                ->groupBy('posts.user_id')
                ->selectRaw('sum(value) as points')
                ->addSelect('posts.user_id')
                ->toBase()
                ->pluck('points', 'user_id');
            $granted = PointGrant::query()
                ->whereIn('user_id', $users->modelKeys())
                ->groupBy('user_id')
                ->selectRaw('sum(points) as total')
                ->addSelect('user_id')
                ->toBase()
                ->pluck('total', 'user_id');
            $changed = new Collection();

            foreach ($users as $user) {
                $user->votes = (int) ($current[$user->id] ?? 0);
                $user->syncOriginalAttribute('votes');
                $user->votes = (int) ($points[$user->id] ?? 0) + (int) ($granted[$user->id] ?? 0);

                if ($user->isDirty('votes')) {
                    $changed->push($user);
                }

                $user->save();
            }

            $this->syncRanks($users);

            return $changed;
        });

        $this->queueGroupChanges($users);

        // A caller's own transaction may still roll the points back.
        User::query()->getConnection()->afterCommit(function () use ($changed): void {
            foreach ($changed as $user) {
                $this->events->dispatch(new UserPointsUpdated($user));
            }
        });

        return $changed->count();
    }

    /**
     * Compares everyone, not only those whose points changed: an interrupted recount is run again
     * after the points were saved.
     *
     * @param Collection<int, User> $users
     */
    protected function queueGroupChanges(Collection $users): void
    {
        $rules = AutoAssignUserGroups::rules($this->settings);

        if ($rules === []) {
            return;
        }

        $held = User::query()->getConnection()->table('group_user')
            ->whereIn('user_id', $users->modelKeys())
            ->get()
            ->groupBy('user_id');

        foreach ($users as $user) {
            $groupIds = $held->get($user->id)?->pluck('group_id') ?? collect();

            if ($groupIds->contains(Group::ADMINISTRATOR_ID)) {
                continue;
            }

            foreach (AutoAssignUserGroups::reached($rules, $user->votes) as $groupId => $shouldHave) {
                if ($groupIds->contains($groupId) !== $shouldHave) {
                    $this->queue->push((new AutoAssignUserGroups($user))->afterCommit());

                    break;
                }
            }
        }
    }

    /**
     * Give members exactly the ranks their points have reached.
     *
     * @param Collection<int, User> $users
     */
    protected function syncRanks(Collection $users): void
    {
        $assigned = $users->first()?->getConnection()->table('rank_users')->whereIn('user_id', $users->modelKeys());

        if ($assigned === null) {
            return;
        }

        $held = (clone $assigned)->get()->groupBy('rank_id');
        $missing = [];

        foreach (Rank::query()->pluck('points', 'id') as $rankId => $needed) {
            $holders = $held->get($rankId)?->pluck('user_id')->all() ?? [];
            $reached = $users->where('votes', '>=', $needed)->modelKeys();

            if ($lost = array_diff($holders, $reached)) {
                (clone $assigned)->where('rank_id', $rankId)->whereIn('user_id', $lost)->delete();
            }

            foreach (array_diff($reached, $holders) as $userId) {
                $missing[] = ['rank_id' => $rankId, 'user_id' => $userId];
            }
        }

        if ($missing) {
            (clone $assigned)->insertOrIgnore($missing);
        }

        $users->each(fn (User $user) => $user->unsetRelation('ranks'));
    }

    /**
     * @param Collection<int, Discussion> $discussions
     *
     * @return int how many had the wrong votes or trending
     */
    public function recountDiscussions(Collection $discussions): int
    {
        $votes = Vote::query()
            ->whereIn('post_id', $discussions->pluck('first_post_id')->filter())
            ->groupBy('post_id')
            ->selectRaw('sum(value) as votes')
            ->addSelect('post_id')
            ->toBase()
            ->pluck('votes', 'post_id');
        $changed = 0;

        foreach ($discussions as $discussion) {
            $discussion->votes = (int) ($votes[$discussion->first_post_id] ?? 0);

            // MySQL and MariaDB return six digits of a float column: 16123.4567 comes back as 16123.5.
            if ($discussion->isDirty('votes') || abs($discussion->trending - $this->trendingScore($discussion)) > 0.1) {
                $changed++;
                $this->calculateTrending($discussion);
            }
        }

        return $changed;
    }
}
