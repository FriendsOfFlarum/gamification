<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('gamification_point_grants', function (Blueprint $table) {
    $table->increments('id');
    $table->unsignedInteger('user_id');
    $table->string('source', 100); // PointGrants::SOURCE_LENGTH
    $table->string('reason', 150); // PointGrants::REASON_LENGTH
    $table->integer('points');
    $table->timestamp('created_at')->nullable();

    $table->unique(['user_id', 'source', 'reason']);
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
});
