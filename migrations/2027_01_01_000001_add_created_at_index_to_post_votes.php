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

// The leaderboard adds up the votes of a period: with the post and the value, the index alone answers that.
return [
    'up' => function (Builder $schema) {
        $schema->table('post_votes', function (Blueprint $table) {
            $table->index(['created_at', 'post_id', 'value']);
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('post_votes', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'post_id', 'value']);
        });
    },
];
