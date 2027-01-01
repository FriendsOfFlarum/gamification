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
use FoF\Gamification\PointGrant;
use FoF\Gamification\Rank;
use FoF\Gamification\Vote;

/**
 * The votes a member has cast and the points they were granted, for flarum/gdpr. Their points and
 * last vote time are columns on `users`: its own User type exports both.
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
                // The row is reused when a member votes again, so its creation may be an earlier vote.
                'voted_at' => ($vote->updated_at ?? $vote->created_at)?->toAtomString(),
            ])
            ->all();

        /** @phpstan-ignore-next-line */
        $ranks = $this->user->ranks()
            ->orderBy('points')
            ->get()
            ->map(fn (Rank $rank): array => ['name' => $rank->name, 'points' => $rank->points])
            ->all();

        $grants = PointGrant::query()
            ->where('user_id', $this->user->id)
            ->orderBy('id')
            ->get()
            ->map(fn (PointGrant $grant): array => [
                'source'     => $grant->source,
                'reason'     => $grant->reason,
                'points'     => $grant->points,
                'granted_at' => $grant->created_at?->toAtomString(),
            ])
            ->all();

        $files = array_filter([
            'gamification/votes.json'          => $votes,
            'gamification/ranks.json'          => $ranks,
            'gamification/granted-points.json' => $grants,
        ]);

        return $files ? array_map(
            fn (string $name, array $data): array => [$name => $this->encodeForExport($data)],
            array_keys($files),
            $files
        ) : null;
    }

    public function anonymize(): void
    {
        // Votes and grants stay with the anonymised account: removing its votes would take points from other members.
    }

    public function delete(): void
    {
        // RecountProvider does it when the account goes, which flarum/gdpr does last.
    }
}
