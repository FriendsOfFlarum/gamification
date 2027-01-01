<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Gamification\Events\LikesConversionStarted;
use FoF\Gamification\Jobs\ConvertLikesToUpvotes;
use FoF\Gamification\Likes;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

class ConvertLikesController implements RequestHandlerInterface
{
    protected const STATUS = 'fof-gamification.convertedLikes';

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Queue $queue,
        protected Dispatcher $events
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        // Once done the status is the number converted, which may be zero.
        if ($this->settings->get(self::STATUS) === null && Likes::exist()) {
            $this->settings->set(self::STATUS, 'converting');

            try {
                $this->queue->push(new ConvertLikesToUpvotes());
            } catch (Throwable $e) {
                // If it never reached the queue, the job can't say that it failed.
                $this->settings->delete(self::STATUS);

                throw $e;
            }

            $this->events->dispatch(new LikesConversionStarted($actor));
        }

        return new EmptyResponse();
    }
}
