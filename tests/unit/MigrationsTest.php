<?php

/*
 * This file is part of fof/gamification.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Gamification\Tests\unit;

use FoF\Gamification\LeaderboardEligibility;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs the migrations as Flarum's installer does: with a connection, but before
 * the application is booted, so no Eloquent models and no container.
 */
class MigrationsTest extends TestCase
{
    protected Builder $schema;

    protected function setUp(): void
    {
        parent::setUp();

        Model::unsetConnectionResolver();

        $manager = new Manager();
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

        $this->schema = $manager->getConnection()->getSchemaBuilder();

        $this->schema->create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username');
        });
        $this->schema->create('groups', fn (Blueprint $table) => $table->increments('id'));
        $this->schema->getConnection()->table('groups')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        $this->schema->create('discussions', fn (Blueprint $table) => $table->increments('id'));
        $this->schema->create('posts', fn (Blueprint $table) => $table->increments('id'));
        $this->schema->create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        $this->schema->create('group_permission', function (Blueprint $table) {
            $table->integer('group_id');
            $table->string('permission');
            $table->timestamp('created_at')->nullable();
            $table->primary(['group_id', 'permission']);
        });
    }

    /**
     * @return array<string, array<string, callable>>
     */
    protected function migrations(): array
    {
        $migrations = [];

        foreach (glob(__DIR__.'/../../migrations/*.php') ?: [] as $file) {
            $migrations[basename($file, '.php')] = require $file;
        }

        return $migrations;
    }

    protected function migrateTo(?string $last = null): void
    {
        foreach ($this->migrations() as $name => $migration) {
            $migration['up']($this->schema);

            if ($name === $last) {
                return;
            }
        }
    }

    #[Test]
    public function they_run_before_the_application_is_booted(): void
    {
        $this->migrateTo();

        $this->assertTrue($this->schema->hasColumns('post_votes', ['post_id', 'user_id', 'value', 'created_at']));
        $this->assertTrue($this->schema->hasIndex('post_votes', ['created_at', 'post_id', 'value']));
        $this->assertTrue($this->schema->hasColumn('discussions', 'trending'));
        $this->assertSame(
            [
                'discussion.downvote_notifications',
                'discussion.upvote_notifications',
                'discussion.votePosts',
                'fof.gamification.viewRankingPage',
            ],
            $this->schema->getConnection()->table('group_permission')->orderBy('permission')->pluck('permission')->all()
        );
    }

    #[Test]
    public function they_can_be_rolled_back_and_run_again(): void
    {
        $this->migrateTo();

        foreach (array_reverse($this->migrations()) as $migration) {
            $migration['down']($this->schema);
        }

        foreach (['post_votes', 'ranks', 'rank_users'] as $table) {
            $this->assertFalse($this->schema->hasTable($table));
        }

        $this->assertFalse($this->schema->hasColumn('users', 'votes'));
        $this->assertFalse($this->schema->hasColumn('discussions', 'votes'));
        $this->assertSame(0, $this->schema->getConnection()->table('group_permission')->count());

        $this->migrateTo();

        $this->assertTrue($this->schema->hasTable('post_votes'));
    }

    #[Test]
    public function the_unique_vote_index_can_be_rolled_back_and_reapplied_on_its_own(): void
    {
        $this->migrateTo();

        $migration = $this->migrations()['2022_10_11_000001_remove_duplicate_votes_and_apply_unique_index'];

        $migration['down']($this->schema);

        // MySQL and MariaDB refuse to drop the unique index while it is the only one the post_id foreign key can use.
        $this->assertTrue($this->schema->hasIndex('post_votes', ['post_id']));
        $this->assertFalse($this->schema->hasIndex('post_votes', ['post_id', 'user_id'], 'unique'));

        $migration['up']($this->schema);
        $migration['down']($this->schema);

        $this->assertTrue($this->schema->hasIndex('post_votes', ['post_id']));
    }

    #[Test]
    public function old_vote_types_become_values(): void
    {
        $this->migrateTo('2019_08_09_000000_add_votes_foreign_keys');

        $db = $this->schema->getConnection();
        $db->table('posts')->insert(['id' => 1]);
        $db->table('post_votes')->insert([
            ['post_id' => 1, 'user_id' => 1, 'type' => 'Up'],
            ['post_id' => 1, 'user_id' => 2, 'type' => 'Down'],
            ['post_id' => 1, 'user_id' => 3, 'type' => 'None'],
        ]);

        $this->migrations()['2020_07_09_000000_change_post_votes_type_column']['up']($this->schema);

        $this->assertEquals([1 => 1, 2 => -1], $db->table('post_votes')->pluck('value', 'user_id')->all());
    }

    #[Test]
    public function old_settings_and_permissions_are_renamed(): void
    {
        $db = $this->schema->getConnection();
        $db->table('settings')->insert([
            ['key' => 'reflar.gamification.iconName', 'value' => 'chevron'],
            ['key' => 'topimage1_path', 'value' => 'gold.png'],
        ]);
        $db->table('group_permission')->insert([
            ['group_id' => 3, 'permission' => 'tag1.discussion.vote'],
            ['group_id' => 3, 'permission' => 'tag2.discussion.vote'],
            ['group_id' => 3, 'permission' => 'tag2.discussion.votePosts'],
        ]);

        $this->migrateTo('2020_08_25_000000_update_tag_permission_names');

        $settings = $db->table('settings')->pluck('value', 'key');
        $this->assertSame('chevron', $settings['fof-gamification.iconName']);
        $this->assertSame('gold.png', $settings['fof-gamification.topimage1_path']);
        $this->assertArrayNotHasKey('reflar.gamification.iconName', $settings);
        $this->assertArrayNotHasKey('topimage1_path', $settings);

        $this->assertSame(
            ['tag1.discussion.votePosts', 'tag2.discussion.votePosts'],
            $db->table('group_permission')->where('permission', 'like', 'tag%')->orderBy('permission')->pluck('permission')->all()
        );
    }

    #[Test]
    public function excluded_usernames_become_ids(): void
    {
        $db = $this->schema->getConnection();
        $db->table('users')->insert([['id' => 1, 'username' => 'alice'], ['id' => 2, 'username' => 'bob'], ['id' => 3, 'username' => 'carol']]);
        $db->table('settings')->insert(['key' => 'fof-gamification.blockedUsers', 'value' => 'alice, carol']);

        $this->migrateTo();

        $this->assertSame('[1,3]', $this->excludedUsers());
    }

    #[Test]
    public function exclusions_a_beta_lost_are_restored_but_chosen_ones_are_kept(): void
    {
        $this->migrateTo();

        $db = $this->schema->getConnection();
        $db->table('users')->insert([['id' => 1, 'username' => 'alice'], ['id' => 2, 'username' => 'bob']]);
        $db->table('settings')->updateOrInsert(['key' => 'fof-gamification.blockedUsers'], ['value' => 'alice']);

        $restore = $this->migrations()['2027_01_01_000000_restore_excluded_users'];

        $restore['up']($this->schema);
        $this->assertSame('[1]', $this->excludedUsers());

        $db->table('settings')->where('key', LeaderboardEligibility::EXCLUDED_USERS)->update(['value' => '[2]']);
        $restore['up']($this->schema);
        $this->assertSame('[2]', $this->excludedUsers());
    }

    private function excludedUsers(): ?string
    {
        return $this->schema->getConnection()->table('settings')->where('key', LeaderboardEligibility::EXCLUDED_USERS)->value('value');
    }
}
