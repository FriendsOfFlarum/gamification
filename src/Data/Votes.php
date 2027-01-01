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
use FoF\Gamification\Jobs\RecountPoints;
use FoF\Gamification\Rank;
use FoF\Gamification\Vote;
use Illuminate\Contracts\Queue\Queue;

/**
 * The votes a member has cast, for flarum/gdpr. Their points and last vote time are columns on
 * `users`: its own User type exports both.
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
                // Changing a vote updates it.
                'voted_at' => ($vote->updated_at ?? $vote->created_at)?->toAtomString(),
            ])
            ->all();

        /** @phpstan-ignore-next-line */
        $ranks = $this->user->ranks()
            ->orderBy('points')
            ->get()
            ->map(fn (Rank $rank): array => ['name' => $rank->name, 'points' => $rank->points])
            ->all();

        $files = array_filter(['gamification/votes.json' => $votes, 'gamification/ranks.json' => $ranks]);

        return $files ? array_map(
            fn (string $name, array $data): array => [$name => $this->encodeForExport($data)],
            array_keys($files),
            $files
        ) : null;
    }

    public function anonymize(): void
    {
        // The votes stay, belonging to the anonymised account, so other members keep their points.
    }

    public function delete(): void
    {
        $recount = RecountPoints::forVotesBy($this->user);

        // Explicitly, not by the foreign key's cascade: SQLite doesn't always enforce it.
        Vote::query()->where('user_id', $this->user->id)->delete();

        $this->user->getConnection()->table('rank_users')->where('user_id', $this->user->id)->delete();

        $recount->queueOn(resolve(Queue::class));
    }
}
