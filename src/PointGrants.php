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

use Closure;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Lets another extension give a member points that every recount keeps, unlike a value written to `users.votes`.
 */
class PointGrants
{
    public const SOURCE_LENGTH = 100;
    public const REASON_LENGTH = 150;

    public function __construct(
        protected Gamification $gamification
    ) {
    }

    /**
     * Grant a member points, once per source and reason. The points may be negative, but not zero.
     *
     * @throws InvalidArgumentException for a guest or unsaved user, zero points, or an over-long source or reason
     *
     * @return bool whether the grant was made; false if the member already had it
     */
    public function grant(User $user, string $source, string $reason, int $points): bool
    {
        $this->assertGrantable($user, $source, $reason);

        if ($points === 0) {
            throw new InvalidArgumentException('A point grant must give or take at least one point.');
        }

        if ($this->find($user, $source, $reason)->exists()) {
            return false;
        }

        return $this->changeGrants($user, function () use ($user, $source, $reason, $points): bool {
            $grant = new PointGrant();
            $grant->user_id = $user->id;
            $grant->source = $source;
            $grant->reason = $reason;
            $grant->points = $points;

            try {
                // A savepoint: on PostgreSQL, a refused insert would otherwise abort the whole transaction.
                return $grant->getConnection()->transaction(fn (): bool => $grant->save());
            } catch (UniqueConstraintViolationException) {
                // A concurrent request made the same grant since the check above.
                return false;
            }
        });
    }

    /**
     * @throws InvalidArgumentException for a guest or unsaved user, or an over-long source or reason
     *
     * @return bool whether there was a grant to take back
     */
    public function revoke(User $user, string $source, string $reason): bool
    {
        $this->assertGrantable($user, $source, $reason);

        return $this->changeGrants($user, fn (): bool => $this->find($user, $source, $reason)->delete() > 0);
    }

    /**
     * The points a member has been granted, across every source.
     */
    public function total(User $user): int
    {
        // MySQL and PostgreSQL return sum() as a numeric string.
        return (int) PointGrant::query()->where('user_id', $user->id)->sum('points');
    }

    /**
     * Changes the grants and recounts together: a grant saved without its recount would be refused as
     * a repeat when the caller tries again, and never reach the member's points.
     *
     * @param Closure(): bool $change whether it changed anything
     */
    protected function changeGrants(User $user, Closure $change): bool
    {
        $recounted = $user->getConnection()->transaction(function () use ($user, $change): ?User {
            // A copy, as recounting saves the model and the caller's may have unsaved changes.
            $member = User::query()->lockForUpdate()->findOrFail($user->id);

            if (!$change()) {
                return null;
            }

            $this->gamification->refreshPoints($member);

            return $member;
        });

        if ($recounted === null) {
            return false;
        }

        $user->votes = $recounted->votes;
        $user->syncOriginalAttribute('votes');
        $user->unsetRelation('ranks');

        return true;
    }

    /**
     * @return Builder<PointGrant>
     */
    protected function find(User $user, string $source, string $reason): Builder
    {
        return PointGrant::query()
            ->where('user_id', $user->id)
            ->where('source', $source)
            ->where('reason', $reason);
    }

    /**
     * SQLite doesn't enforce a column's length and MySQL may truncate to it, which would make two
     * different reasons the same grant.
     */
    protected function assertGrantable(User $user, string $source, string $reason): void
    {
        if (!$user->exists) {
            throw new InvalidArgumentException('Points can only be granted to a saved user.');
        }

        if (mb_strlen($source) > self::SOURCE_LENGTH || mb_strlen($reason) > self::REASON_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'A point grant source is limited to %d characters and its reason to %d.',
                self::SOURCE_LENGTH,
                self::REASON_LENGTH
            ));
        }
    }
}
