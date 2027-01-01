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

        foreach ([1, 2, 3] as $num) {
            if ($value = $db->table('settings')->where('key', $key = "topimage{$num}_path")->value('value')) {
                $db->table('settings')->updateOrInsert(['key' => "fof-gamification.$key"], ['value' => $value]);
                $db->table('settings')->where('key', $key)->delete();
            }
        }
    },
    'down' => function (Builder $schema) {
        //
    },
];
