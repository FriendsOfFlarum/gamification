<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();

        $keys = [
            'convertedLikes',
            'amountPerPost',
            'amountPerDiscussion',
            'postStartAmount',
            'rankAmt',
            'iconName',
            'blockedUsers',
            'pointsPlaceholder',
            'autoUpvotePosts',
            'customRankingImages',
        ];

        foreach ($keys as $key) {
            $value = $db->table('settings')->where('key', $full = "reflar.gamification.$key")->value('value');

            if ($value !== null) {
                $db->table('settings')->updateOrInsert(['key' => "fof-gamification.$key"], ['value' => $value]);
                $db->table('settings')->where('key', $full)->delete();
            }
        }
    },
    'down' => function (Builder $schema) {
        //
    },
];
