# Gamification by FriendsOfFlarum

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/gamification.svg)](https://packagist.org/packages/fof/gamification) [![OpenCollective](https://img.shields.io/badge/opencollective-fof-blue.svg)](https://opencollective.com/fof/donate)  

A [Flarum](https://flarum.org) extension. Members vote on posts, earn points and ranks for the votes they receive, and compete on a leaderboard.

- **Votes:** upvotes and downvotes, or upvotes only, on every post or just the first one of a discussion. You choose which tags have voting, and who may vote, see the totals and see who voted.
- **Sorting:** sort discussions by votes, or by trending, which weighs the votes on the first post against its age.
- **Points and ranks:** a member's points are the upvotes minus the downvotes on their posts. Ranks are titles they earn by reaching a number of points, shown next to their name.
- **Automatic groups:** members join and leave groups as their points change.
- **Leaderboard:** the best members by posts written, discussions started, or votes received, for a day, a week, a month, a year or all time. Scores can be up to five minutes old.

Version 2 requires Flarum 2.1.1 or later.

### Installation

```sh
composer require fof/gamification:"*"
```

Then enable the extension, and choose the tags with voting on its settings page. If your forum used Likes, you can turn its likes into upvotes there.

### Updating

```sh
composer update fof/gamification:"*"
php flarum migrate
php flarum cache:clear
```

Upgrading from version 1 or a 2.0 beta? Check the automatic group rules in the settings first. Rules saved there were never applied before; now members join and leave those groups, and gain their permissions, as their points change.

### Works with

All of these are optional:

- **Realtime** or **Pusher**: votes appear on open discussions without a reload. Pusher only does so for posts guests can see.
- **GDPR**: votes are part of a member's data export, and go when their account is deleted.
- **Audit**: changes to ranks, and converting likes, are logged.
- **Suspend**: suspended members can be left off the leaderboard.
- **Likes**: existing likes can be converted into upvotes.
- **MCP**: AI assistants can read the ranks and the leaderboard, and vote as the member they act for.

### Commands

Points, ranks and trending keep themselves up to date. Run these after importing data, changing the rules, or using the forum with the extension disabled:

| Command | What it does |
| --- | --- |
| `php flarum fof:gamification:resync` | Recounts the votes and trending of every discussion. |
| `php flarum fof:gamification:resyncUsers` | Recounts the points and ranks of every member. |
| `php flarum fof:gamification:assign-groups` | Applies the automatic group rules to every member. Members who don't match a rule are taken out of its group, even if they were added by hand. |

### Adding a leaderboard ranking

Other extensions can add their own way of ranking members. Implement `FoF\Gamification\Leaderboard\MetricInterface` and register it in `extend.php`:

```php
use Flarum\Extend;
use FoF\Gamification\Extend\LeaderboardMetric;

return [
    (new Extend\Conditional())
        ->whenExtensionEnabled('fof-gamification', fn () => [
            (new LeaderboardMetric())
                ->add(AcceptedAnswers::class),
        ]),
];
```

### Links

[<img src="https://opencollective.com/fof/donate/button@2x.png?color=blue" height="25" />](https://opencollective.com/fof/donate)

- [Packagist](https://packagist.org/packages/fof/gamification)
- [GitHub](https://github.com/FriendsOfFlarum/gamification)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
