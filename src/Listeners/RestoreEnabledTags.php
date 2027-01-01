<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Listeners;

use Flarum\Settings\Event\Reset;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Gamification\EnabledTags;
use Illuminate\Database\ConnectionInterface;

/**
 * Resetting the settings deletes the list of tags, which would leave voting on everywhere while the
 * settings page shows no tag chosen.
 */
class RestoreEnabledTags
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected ConnectionInterface $connection
    ) {
    }

    public function handle(Reset $event): void
    {
        if (!in_array(EnabledTags::SETTING, $event->keys, true)) {
            return;
        }

        /** @var \Illuminate\Database\Connection $connection */
        $connection = $this->connection;
        $value = EnabledTags::initialValue($connection->getSchemaBuilder());

        if ($value !== null) {
            $this->settings->set(EnabledTags::SETTING, $value);
        }
    }
}
