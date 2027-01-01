<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use FoF\Gamification\LeaderboardEligibility;
use Illuminate\Database\Schema\Builder;

/**
 * Move the leaderboard exclusion list from a free-text list of usernames to a
 * list of user ids.
 *
 * Usernames were a poor key: they change, and when they did the exclusion
 * silently lapsed with nothing to show the admin it had. Ids do not.
 *
 * Names that no longer resolve to a user are dropped — they were already doing
 * nothing — and the original setting is left in place so an admin can see what
 * the list used to say.
 */
return [
    'up' => function (Builder $schema) {
        $connection = $schema->getConnection();

        if ($connection->table('settings')->where('key', LeaderboardEligibility::EXCLUDED_USERS)->exists()) {
            return;
        }

        $connection->table('settings')->insert([
            'key'   => LeaderboardEligibility::EXCLUDED_USERS,
            'value' => json_encode(LeaderboardEligibility::legacyExcludedUserIds($connection)),
        ]);
    },
    'down' => function (Builder $schema) {
        $schema->getConnection()->table('settings')
            ->where('key', LeaderboardEligibility::EXCLUDED_USERS)
            ->delete();
    },
];
