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

use Flarum\Database\AbstractModel;

class Likes extends AbstractModel
{
    /**
     * {@inheritDoc}
     */
    protected $table = 'post_likes';

    /**
     * {@inheritDoc}
     */
    public $incrementing = false;

    /**
     * The table stays when flarum/likes is disabled, and is never there where it wasn't enabled.
     */
    public static function exist(): bool
    {
        return static::query()->getConnection()->getSchemaBuilder()->hasTable((new static())->getTable());
    }
}
