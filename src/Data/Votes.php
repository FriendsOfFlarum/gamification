<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Data;

use Flarum\Gdpr\Data\Type;
use FoF\Gamification\Vote;

/**
 * The votes a member has cast, for flarum/gdpr. Their points and last vote time are columns on
 * `users`, which its own User type exports and clears.
 */
class Votes extends Type
{
    public static function dataType(): string
    {
        return 'GamificationVotes';
    }

    public static function piiFields(): array
    {
        return ['last_vote_time'];
    }

    public function export(): ?array
    {
        $votes = Vote::query()
            ->where('user_id', $this->user->id)
            ->where('value', '!=', 0)
            ->orderBy('id')
            ->get()
            ->map(fn (Vote $vote): array => [
                'post_id'  => $vote->post_id,
                'vote'     => $vote->isUpvote() ? 'up' : 'down',
                'voted_at' => $vote->created_at?->toAtomString(),
            ])
            ->all();

        return $votes ? [['gamification/votes.json' => $this->encodeForExport($votes)]] : null;
    }

    public function anonymize(): void
    {
        // The votes stay, belonging to the anonymised account, so other members keep their points.
    }

    public function delete(): void
    {
        // Explicitly, not by the foreign key's cascade: SQLite doesn't always enforce it.
        Vote::query()->where('user_id', $this->user->id)->delete();

        $this->user->getConnection()->table('rank_users')->where('user_id', $this->user->id)->delete();
    }
}
