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

use Flarum\Admin\LogoValidator;
use Flarum\Api\Controller\UploadImageController;
use Illuminate\Support\Arr;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

class UploadTopImageController extends UploadImageController
{
    protected const SIZE = 150;

    protected ?string $validator = LogoValidator::class;

    protected function makeImage(UploadedFileInterface $file): EncodedImageInterface
    {
        return $this->imageManager->read($file->getStream()->getMetadata('uri'))
            ->cover(self::SIZE, self::SIZE)
            ->toWebp();
    }

    protected function filenamePrefix(ServerRequestInterface $request): string
    {
        return 'topimage'.Arr::get($request->getQueryParams(), 'id');
    }

    protected function filePathSettingKey(ServerRequestInterface $request, UploadedFileInterface $file): string
    {
        return "fof-gamification.{$this->filenamePrefix($request)}_path";
    }
}
