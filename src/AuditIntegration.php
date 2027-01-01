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

use Flarum\Audit\AuditLogger;
use FoF\Gamification\Events\LikesConversionStarted;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * What flarum/audit records: admin changes to the ranks, and converting likes. Votes are left out, there are far too many
 * to be useful.
 */
class AuditIntegration
{
    /**
     * @var string[]
     */
    public static array $actions = [
        'fof-gamification.rank_created',
        'fof-gamification.rank_updated',
        'fof-gamification.rank_deleted',
        'fof-gamification.likes_converted',
    ];

    public function __invoke(Container $container): void
    {
        $events = $container->make(Dispatcher::class);

        $events->listen('eloquent.created: '.Rank::class, [$this, 'rankCreated']);
        $events->listen('eloquent.updated: '.Rank::class, [$this, 'rankUpdated']);
        $events->listen('eloquent.deleted: '.Rank::class, [$this, 'rankDeleted']);
        $events->listen(LikesConversionStarted::class, [$this, 'likesConverted']);
    }

    public function rankCreated(Rank $rank): void
    {
        AuditLogger::log('fof-gamification.rank_created', $this->rank($rank) + ['points' => $rank->points]);
    }

    public function rankUpdated(Rank $rank): void
    {
        foreach (array_keys($rank->getChanges()) as $key) {
            AuditLogger::log('fof-gamification.rank_updated', $this->rank($rank) + [
                'key'       => $key,
                'old_value' => $rank->getOriginal($key),
                'new_value' => $rank->getAttribute($key),
            ]);
        }
    }

    public function rankDeleted(Rank $rank): void
    {
        AuditLogger::log('fof-gamification.rank_deleted', $this->rank($rank));
    }

    public function likesConverted(): void
    {
        AuditLogger::log('fof-gamification.likes_converted');
    }

    /**
     * @return array{rank_id: int, rank: string}
     */
    protected function rank(Rank $rank): array
    {
        return ['rank_id' => $rank->id, 'rank' => $rank->name];
    }
}
