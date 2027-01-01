<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Console;

use Flarum\Discussion\Discussion;
use FoF\Gamification\Gamification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class ResyncDiscussionVotes extends Command
{
    protected $signature = 'fof:gamification:resync';
    protected $description = 'Resync discussion vote counts and trending';

    protected int $updateCount = 0;

    public function __construct(protected Gamification $gamification)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        $this->info('Syncing discussion votes. This may take some time if you have many discussions!');

        $this->output->progressStart(Discussion::query()->count());

        Discussion::query()->chunkById(Gamification::CHUNK_SIZE, function (Collection $discussions) {
            $this->updateCount += $this->gamification->recountDiscussions($discussions);

            $this->output->progressAdvance($discussions->count());
        });

        $this->output->progressFinish();

        $this->info("Updated {$this->updateCount} discussions.");
    }
}
