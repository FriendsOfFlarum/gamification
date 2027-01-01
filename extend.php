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

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Sort\SortColumn;
use Flarum\Audit\Extend\Audit;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Extend;
use Flarum\Frontend\Document;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Mcp\Extend\Mcp;
use Flarum\Post\Event\Deleted;
use Flarum\Post\Event\Posted;
use Flarum\Post\Filter\PostSearcher;
use Flarum\Post\Post;
use Flarum\Realtime\Extend\Realtime;
use Flarum\Settings\Event\Reset;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
use FoF\Gamification\Api\Controllers;
use FoF\Gamification\Notification\VoteBlueprint;

$ownVote = fn ($query, Context $context) => $query->where('user_id', $context->getActor()->id ?? 0);

return [
    (new Extend\Frontend('admin'))
        ->css(__DIR__.'/resources/less/admin/extension.less')
        ->js(__DIR__.'/js/dist/admin.js')
        ->content(function (Document $document) {
            $document->payload['fof-gamification.canConvertLikes'] = Likes::exist();
        }),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/resources/less/forum/extension.less')
        ->route('/rankings', 'rankings'),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Model(User::class))
        ->cast('votes', 'int')
        ->cast('rank', 'string')
        ->cast('last_vote_time', 'datetime')
        ->belongsToMany('ranks', Rank::class, 'rank_users'),

    (new Extend\Model(Post::class))
        ->belongsToMany('votes', User::class, 'post_votes', 'post_id', 'user_id')
        ->relationship('upvotes', function (Post $post) {
            return $post->votes()->where('value', '>', 0);
        })
        ->relationship('downvotes', function (Post $post) {
            return $post->votes()->where('value', -1);
        })
        ->relationship('actualvotes', function (Post $post) {
            return $post->hasMany(Vote::class, 'post_id');
        }),

    (new Extend\Model(Discussion::class))
        ->cast('votes', 'int')
        ->cast('trending', 'float'),

    (new Extend\Routes('api'))
        ->post('/fof/gamification/convert', 'fof.gamification.convert', Controllers\ConvertLikesController::class)
        ->post('/fof/gamification/topimage{id:[1-3]}', 'fof.topImage.add', Controllers\UploadTopImageController::class)
        ->delete('/fof/gamification/topimage{id:[1-3]}', 'fof.topImage.delete', Controllers\DeleteTopImageController::class),

    (new Extend\Policy())
        ->modelPolicy(Post::class, Access\PostPolicy::class),

    (new Extend\Event())
        ->listen(Posted::class, Listeners\AddVoteHandler::class)
        ->listen(Deleted::class, Listeners\RemoveVoteHandler::class)
        ->listen(Started::class, Listeners\AddDiscussionVotes::class)
        ->listen(Reset::class, Listeners\RestoreEnabledTags::class)
        ->subscribe(Listeners\QueueJobs::class),

    new Extend\ApiResource(Api\Resource\RankResource::class),
    new Extend\ApiResource(Api\Resource\LeaderboardResource::class),

    (new Extend\Settings())
        ->default('fof-gamification.iconName', 'thumbs')
        ->default('fof-gamification.iconNameAlt', 'arrow')
        ->default('fof-gamification.showVotesOnDiscussionPage', true)
        ->default('fof-gamification.useAlternateLayout', false)
        ->default('fof-gamification.upVotesOnly', false)
        ->default('fof-gamification.autoUpvotePosts', false)
        ->default('fof-gamification.rateLimit', false)
        ->default('fof-gamification.autoAssignedGroups', '[]')
        ->default('fof-gamification.altPostVotingUi', false)
        ->default('fof-gamification.blockedUsers', '')
        ->default(LeaderboardEligibility::EXCLUDED_USERS, '[]')
        ->default(LeaderboardEligibility::EXCLUDED_GROUPS, '[]')
        ->default(LeaderboardEligibility::EXCLUDE_SUSPENDED, true)
        ->default(Leaderboard\MetricRegistry::DEFAULT_METRIC, Leaderboard\Metric\PostsWritten::KEY)
        ->default(Leaderboard\Period::DEFAULT_PERIOD, Leaderboard\Period::Year->value)
        ->default('fof-gamification.rankAmt', 2)
        ->default('fof-gamification.topimage1_path', '')
        ->default('fof-gamification.topimage2_path', '')
        ->default('fof-gamification.topimage3_path', '')
        ->default('fof-gamification.firstPostOnly', true)
        ->default('fof-gamification.allowSelfVotes', true)
        ->default(EnabledTags::SETTING, '')
        ->serializeToForum('fof-gamification.showVotesOnDiscussionPage', 'fof-gamification.showVotesOnDiscussionPage', 'boolval')
        ->serializeToForum('fof-gamification.useAlternateLayout', 'fof-gamification.useAlternateLayout', 'boolval')
        ->serializeToForum('fof-gamification.upVotesOnly', 'fof-gamification.upVotesOnly', 'boolval')
        ->serializeToForum('fof-gamification.altPostVotingUi', 'fof-gamification.altPostVotingUi', 'boolval')
        ->serializeToForum('fof-gamification.iconName', 'fof-gamification.iconName')
        ->serializeToForum('fof-gamification.iconNameAlt', 'fof-gamification.iconNameAlt')
        ->serializeToForum('fof-gamification.rankAmt', 'fof-gamification.rankAmt', 'intval')
        ->serializeToForum('fof-gamification.firstPostOnly', 'fof-gamification.firstPostOnly', 'boolval'),

    (new Extend\ApiResource(Resource\UserResource::class))
        ->endpoint(['show', 'update', 'create', 'index'], function (Endpoint\Show|Endpoint\Update|Endpoint\Create|Endpoint\Index $endpoint) {
            return $endpoint->addDefaultInclude(['ranks']);
        })
        ->fields(Api\UserResourceFields::class)
        ->sorts(fn () => [
            SortColumn::make('votes')
                ->visible(function (Context $context) {
                    return $context->getActor()->can('fof.gamification.viewRankingPage');
                }),
        ]),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->fields(Api\DiscussionResourceFields::class)
        ->sorts(fn () => [
            SortColumn::make('trending')
                ->descendingAlias('trending'),
            SortColumn::make('votes')
                ->descendingAlias('votes'),
        ])
        // The discussion's vote fields resolve through its first post, so load
        // it and the actor's own vote on it for the whole page at once.
        ->endpoint('index', function (Endpoint\Index $endpoint) {
            return $endpoint
                // The first post is loaded unconstrained. Narrowing it to the
                // gamified tags skipped the dependent vote load on pages that
                // carry none, but `eagerLoadWhere()` feeds `loadMissing()`, and
                // a relation loaded with no match is still *marked* loaded — so
                // a discussion outside those tags served `firstPost` as
                // present-and-null, and a client that explicitly asked for
                // `include=firstPost` was handed nothing. Flarum's admin
                // announcements widget reads its excerpts from that include and
                // rendered every card blank.
                //
                // The saving belongs on the votes load itself, which is what was
                // ever worth avoiding: it is this extension's query, and
                // narrowing it changes no relation the API promises.
                ->eagerLoad('firstPost')
                ->eagerLoadWhere('firstPost.actualvotes', function ($query, Context $context) {
                    // Only the discussions gamification applies to can show a
                    // vote, so there is nothing to fetch for the rest. This
                    // query is on `post_votes`, so the gate is applied through
                    // the vote's own post.
                    $query->whereHas('post', function ($posts) {
                        resolve(TagGate::class)->constrainToEnabled($posts);
                    });

                    // A guest has no votes to find; constraining on a null id
                    // would run the query anyway and match nothing.
                    $query->where('user_id', $context->getActor()->id ?? 0);
                });
        })
        // Without these, serializing the first and last post loads every vote on them.
        ->endpoint('show', function (Endpoint\Show $endpoint) use ($ownVote) {
            return $endpoint
                ->eagerLoadWhere('firstPost.actualvotes', $ownVote)
                ->eagerLoadWhere('lastPost.actualvotes', $ownVote);
        }),

    (new Extend\ApiResource(Resource\PostResource::class))
        ->fields(Api\PostResourceFields::class)
        ->endpoint(['index', 'show', 'create', 'update'], function (Endpoint\Index|Endpoint\Show|Endpoint\Create|Endpoint\Update $endpoint) {
            return $endpoint->addDefaultInclude(['user.ranks']);
        })
        ->endpoint(['index', 'show', 'update'], function (Endpoint\Index|Endpoint\Show|Endpoint\Update $endpoint) use ($ownVote) {
            return $endpoint
                ->eagerLoadWhere('actualvotes', $ownVote)
                // Each post serializes its discussion, whose own vote fields
                // resolve through that discussion's first post. Without these
                // the first post and its votes were fetched one discussion at
                // a time.
                ->eagerLoad('discussion.firstPost')
                ->eagerLoadWhere('discussion.firstPost.actualvotes', $ownVote)
                // Serializing a voter reads their groups.
                ->eagerLoadWhenIncluded(['upvotes' => ['upvotes.groups'], 'downvotes' => ['downvotes.groups']]);
        }),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(Api\ForumResourceFields::class)
        ->endpoint('show', function (Endpoint\Show $endpoint) {
            return $endpoint->addDefaultInclude(['ranks']);
        }),

    (new Extend\Notification())
        ->type(VoteBlueprint::class, ['alert']),

    (new Extend\ServiceProvider())
        ->register(Provider\LeaderboardProvider::class)
        ->register(Provider\RecountProvider::class),

    (new Extend\Console())
        ->command(Console\ResyncUserVotes::class)
        ->command(Console\AutoAssignGroups::class)
        ->command(Console\ResyncDiscussionVotes::class),

    (new Extend\View())
        ->namespace('fof-gamification', __DIR__.'/resources/views'),

    (new Extend\SearchDriver(\Flarum\Search\Database\DatabaseSearchDriver::class))
        ->addFilter(DiscussionSearcher::class, Search\TrendingFilter::class)
        ->addFilter(PostSearcher::class, Filter\VotedFilter::class)
        ->addFilter(UserSearcher::class, Filter\RankableFilter::class),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-pusher', fn () => [
            (new Extend\Event())
                ->listen(Events\PostWasVoted::class, Listeners\PushNewVote::class),
        ])
        ->whenExtensionEnabled('flarum-realtime', fn () => [
            (new Realtime())
                ->broadcastModelEvent(
                    Events\PostWasVoted::class,
                    fn (Events\PostWasVoted $event) => $event->vote->post,
                    fn (Events\PostWasVoted $event) => $event->vote->user,
                    'voteMutation'
                ),
        ])
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new UserData())
                ->addType(Data\Votes::class),
        ])
        ->whenExtensionEnabled('flarum-audit', fn () => [
            (new Audit())
                ->using(new AuditIntegration()),
        ])
        ->whenExtensionEnabled('flarum-mcp', fn () => [
            (new Mcp())
                ->describe('ranks', 'Titles members earn by reaching a number of points. A member\'s points are the upvotes minus the downvotes on their posts, plus any points other extensions have granted them.')
                ->describe('leaderboard-entries', 'The leaderboard, best first. Choose the ranking with filter[metric] and the window with filter[period]: day, week, month, year or all. The forum resource lists the metrics in `fof-gamification.leaderboardMetrics`.'),
        ]),
];
