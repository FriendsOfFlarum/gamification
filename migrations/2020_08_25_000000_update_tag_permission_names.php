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
use Illuminate\Support\Str;

$rename = function (Builder $schema, string $from, string $to): void {
    $db = $schema->getConnection();

    $db->transaction(function () use ($db, $from, $to) {
        $rows = $db->table('group_permission')->where('permission', 'like', "%.$from")->get();

        foreach ($rows as $row) {
            $db->table('group_permission')->insertOrIgnore([
                'permission' => Str::replaceLast($from, $to, $row->permission),
            ] + (array) $row);
        }

        $db->table('group_permission')->where('permission', 'like', "%.$from")->delete();
    });
};

return [
    'up'   => fn (Builder $schema) => $rename($schema, 'discussion.vote', 'discussion.votePosts'),
    'down' => fn (Builder $schema) => $rename($schema, 'discussion.votePosts', 'discussion.vote'),
];
