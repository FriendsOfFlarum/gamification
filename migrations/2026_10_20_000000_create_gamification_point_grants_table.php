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
use Illuminate\Database\Schema\Builder;

return Migration::createTable('gamification_point_grants', function (Blueprint $table, Builder $schema) {
    $table->increments('id');
    $table->unsignedInteger('user_id');
    $table->string('source', 100); // PointGrants::SOURCE_LENGTH
    $table->string('reason', 150); // PointGrants::REASON_LENGTH
    $table->integer('points');
    $table->timestamp('created_at')->nullable();

    // The generated name would barely fit MySQL's limit with a long table prefix. Laravel doesn't prefix
    // a given name, and PostgreSQL and SQLite need it unique across tables.
    $table->unique(['user_id', 'source', 'reason'], $schema->getConnection()->getTablePrefix().'point_grants_user_source_reason');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
});
