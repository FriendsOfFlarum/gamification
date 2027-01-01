<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Jobs;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Event\GroupsChanged;
use Flarum\User\User;
use FoF\Gamification\Events\GroupsAutomaticallyChanged;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class AutoAssignUserGroups implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public bool $deleteWhenMissingModels = true;

    public int $statsAdded = 0;
    public int $statsRemoved = 0;

    public function __construct(
        protected User $user
    ) {
    }

    /**
     * @return array<int, array{groupId?: int, minPoints?: int|null, maxPoints?: int|null}>
     */
    public static function rules(SettingsRepositoryInterface $settings): array
    {
        return json_decode($settings->get('fof-gamification.autoAssignedGroups') ?: '[]', true) ?: [];
    }

    /**
     * Any one of a group's rules is enough.
     *
     * @param array<int, array{groupId?: int, minPoints?: int|null, maxPoints?: int|null}> $rules
     *
     * @return array<int, bool> by group ID, whether a member with these points belongs to it
     */
    public static function reached(array $rules, int $points): array
    {
        $reached = [];

        foreach ($rules as $entry) {
            $id = (int) Arr::get($entry, 'groupId');
            $min = Arr::get($entry, 'minPoints');
            $max = Arr::get($entry, 'maxPoints');

            // The UI doesn't offer admin, but we'll skip it here in case it was manually added in the database
            // This way we never add or remove the admin group
            // Also ignore the 2 virtual groups
            if (in_array($id, [Group::ADMINISTRATOR_ID, Group::MEMBER_ID, Group::GUEST_ID])) {
                continue;
            }

            // If an entry has min=null and max=null, it will never match, which is intentional as it allows "deprecating" a group that will be progressively removed
            // Or removed in one go with the console command before deleting the rule entry
            $matches = (!is_null($min) || !is_null($max))
                && (is_null($min) || $points >= $min)
                && (is_null($max) || $points <= $max);

            $reached[$id] = ($reached[$id] ?? false) || $matches;
        }

        return $reached;
    }

    public function handle(SettingsRepositoryInterface $settings, Dispatcher $dispatcher): void
    {
        $entries = self::rules($settings);

        if ($entries === []) {
            return;
        }

        // Locked, so that two workers can't each decide from points the other has since replaced.
        $oldGroups = $this->user->getConnection()->transaction(function () use ($entries) {
            $user = User::query()->lockForUpdate()->find($this->user->id);

            if (!$user || $user->isAdmin()) {
                return null;
            }

            $this->user = $user;

            return $this->assign($entries);
        });

        if ($oldGroups !== null) {
            // Must trigger both our custom event and Flarum original event
            // because event listeners don't automatically receive our custom event even if it extends the original
            $dispatcher->dispatch(new GroupsAutomaticallyChanged($this->user, $oldGroups));
            $dispatcher->dispatch(new GroupsChanged($this->user, $oldGroups));
        }
    }

    /**
     * @param array<int, array{groupId?: int, minPoints?: int|null, maxPoints?: int|null}> $entries
     *
     * @return Group[]|null the groups before, if they changed
     */
    protected function assign(array $entries): ?array
    {
        $groupsToAdd = [];
        $groupsToRemove = [];

        /**
         * @var Collection $currentUserGroupIds
         */
        $currentUserGroupIds = $this->user->groups->pluck('id');

        foreach (self::reached($entries, $this->user->votes) as $id => $shouldHave) {
            if ($currentUserGroupIds->contains($id) === $shouldHave) {
                continue;
            }

            if ($shouldHave) {
                $groupsToAdd[] = $id;
            } else {
                $groupsToRemove[] = $id;
            }
        }

        if ($groupsToAdd) {
            // A rule outlives its group when the group is deleted.
            $groupsToAdd = Group::query()->whereKey($groupsToAdd)->pluck('id')->all();
        }

        $this->statsAdded = count($groupsToAdd);
        $this->statsRemoved = count($groupsToRemove);

        if ($this->statsAdded + $this->statsRemoved === 0) {
            return null;
        }

        $oldGroups = $this->user->groups->all();

        $this->user->groups()->syncWithoutDetaching($groupsToAdd);

        if ($groupsToRemove) {
            $this->user->groups()->detach($groupsToRemove);
        }

        // The listeners must see the new groups.
        $this->user->unsetRelation('groups');

        return $oldGroups;
    }
}
