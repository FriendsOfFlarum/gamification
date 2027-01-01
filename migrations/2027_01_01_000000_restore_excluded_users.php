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
 * The 2.0 betas always migrated the excluded users to an empty list. Forums whose list is still
 * empty get back the members their old setting names.
 */
return [
    'up' => function (Builder $schema) {
        $connection = $schema->getConnection();
        $ids = LeaderboardEligibility::legacyExcludedUserIds($connection);

        if ($ids !== []) {
            $connection->table('settings')
                ->where('key', LeaderboardEligibility::EXCLUDED_USERS)
                ->where('value', '[]')
                ->update(['value' => json_encode($ids)]);
        }
    },
    'down' => function (Builder $schema) {
    },
];
