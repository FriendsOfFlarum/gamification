<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use FoF\Gamification\Tests\EnhancedTestCase;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class TopImageTest extends EnhancedTestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-gamification');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    public static function topImagesProvider()
    {
        return [
            [1],
            [2],
            [3],
        ];
    }

    #[Test]
    #[DataProvider('topImagesProvider')]
    public function normal_user_cannot_upload_top_image(int $imageNo)
    {
        $response = $this->send(
            $this->request(
                'POST',
                "/api/fof/gamification/topimage{$imageNo}",
                [
                    'authenticatedAs' => 2,
                ]
            )
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    private function upload(int $imageNo, string $fixture = 'topimage.png', string $type = 'image/png'): ResponseInterface
    {
        return $this->send(
            $this->request('POST', "/api/fof/gamification/topimage{$imageNo}", [
                'authenticatedAs' => 1,
                'multipart'       => [
                    ['name' => "topimage{$imageNo}", 'type' => $type] + $this->uploadFile($this->fixtures($fixture)),
                ],
            ])
        );
    }

    private function storedPath(int $imageNo): ?string
    {
        return $this->database()->table('settings')->where('key', "fof-gamification.topimage{$imageNo}_path")->value('value');
    }

    private function assets(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('flarum-assets');
    }

    #[Test]
    #[DataProvider('topImagesProvider')]
    public function admin_can_upload_replace_and_remove_a_top_image(int $imageNo)
    {
        $response = $this->upload($imageNo);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $first = $this->storedPath($imageNo);
        $this->assertNotEmpty($first);
        $this->assertTrue($this->assets()->exists($first));
        $this->assertStringContainsString(
            $first,
            json_decode((string) $response->getBody(), true)['data']['attributes']["fof-gamification.topimage{$imageNo}Url"]
        );

        $this->upload($imageNo);

        $second = $this->storedPath($imageNo);
        $this->assertNotSame($first, $second);
        $this->assertFalse($this->assets()->exists($first), 'the replaced file is cleaned up');

        $response = $this->send(
            $this->request('DELETE', "/api/fof/gamification/topimage{$imageNo}", ['authenticatedAs' => 1])
        );

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($this->storedPath($imageNo));
        $this->assertFalse($this->assets()->exists($second));
    }

    #[Test]
    public function removing_an_image_that_was_never_set_is_harmless()
    {
        $response = $this->send($this->request('DELETE', '/api/fof/gamification/topimage1', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function normal_user_cannot_remove_a_top_image()
    {
        $response = $this->send($this->request('DELETE', '/api/fof/gamification/topimage1', ['authenticatedAs' => 2]));

        $this->assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function only_the_three_places_have_an_image()
    {
        $this->assertSame(404, $this->upload(4)->getStatusCode());
    }

    #[Test]
    public function a_file_that_is_not_an_image_is_refused()
    {
        $this->assertSame(422, $this->upload(1, 'not-an-image.txt', 'text/plain')->getStatusCode());
    }
}
