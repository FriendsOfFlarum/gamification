<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->table('post_votes', function (Blueprint $table) {
            $table->integer('value')->default(0);
        });

        $votes = fn () => $schema->getConnection()->table('post_votes');

        $votes()->where('type', 'Up')->update(['value' => 1]);
        $votes()->where('type', 'Down')->update(['value' => -1]);
        $votes()->where('value', 0)->delete();

        $schema->table('post_votes', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    },
    'down' => function (Builder $schema) {
        //
    },
];
