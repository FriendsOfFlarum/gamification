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

use Flarum\User\User;
use FoF\Gamification\Gamification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class ResyncUserVotes extends Command
{
    protected $signature = 'fof:gamification:resyncUsers';
    protected $description = 'Resync user vote counts';

    protected int $updateCount = 0;

    public function __construct(protected Gamification $gamification)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        $this->info('Syncing user votes. This may take some time if you have many users!');

        $this->output->progressStart(User::query()->count());

        User::query()->chunkById(Gamification::CHUNK_SIZE, function (Collection $users) {
            $this->updateCount += $this->gamification->recountUsers($users);

            $this->output->progressAdvance($users->count());
        });

        $this->output->progressFinish();

        $this->info("Updated {$this->updateCount} users.");
    }
}
