# Gamification by FriendsOfFlarum

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/gamification.svg)](https://packagist.org/packages/fof/gamification) [![OpenCollective](https://img.shields.io/badge/opencollective-fof-blue.svg)](https://opencollective.com/fof/donate)  

A [Flarum](https://flarum.org) extension. Members vote on posts, earn points and ranks for the votes they receive, and compete on a leaderboard.

- **Votes:** upvotes and downvotes, or upvotes only, on every post or just the first one of a discussion. You choose which tags have voting, and who may vote, see the totals and see who voted.
- **Sorting:** sort discussions by votes, or by trending, which weighs the votes on the first post against its age.
- **Points and ranks:** a member's points are the upvotes minus the downvotes on their posts, plus any that other extensions grant them. Ranks are titles they earn by reaching a number of points, shown next to their name.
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
- **GDPR**: votes and granted points are part of a member's data export, and go when their account is deleted.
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

### Granting points from another extension

A member's points are recounted from the votes on their posts, so writing to `users.votes` directly does not last. To give points for something else, such as a completed quest, use the `PointGrants` service:

```php
use FoF\Gamification\PointGrants;

$grants = resolve(PointGrants::class);

// Give 10 points, once: granting the same source and reason again does
// nothing and returns false. Points may be negative, but not zero.
$grants->grant($user, 'my-extension', 'quest:42', 10);

// Take them back. Returns false if there was nothing to revoke.
$grants->revoke($user, 'my-extension', 'quest:42');

// Everything the member has been granted, across all extensions.
$grants->total($user);
```

`source` names your extension (up to 100 characters) and `reason` what the points were for (up to 150). Use plain machine-readable reasons such as `quest:42`, with nothing personal or internal in them: members see both in their data export, and they stay when an account is anonymized. On MySQL, reasons that differ only in letter case or accents count as the same grant. When a grant or revocation changes a member's total, their ranks are updated and `FoF\Gamification\Events\UserPointsUpdated` is dispatched, as for a vote. If you use a database transaction of your own, grant after it commits: inside it, the recount can miss votes and grants made in the meantime. A member's grants are deleted with them.

Granted points count towards ranks and automatic groups, not the leaderboard: its Score ranking is upvotes minus downvotes. To rank members by what your extension rewards, add a ranking of your own (above).

If gamification is optional for your extension, grant only while it is enabled: register the listener that does it inside `whenExtensionEnabled('fof-gamification', …)`, as above, or check `ExtensionManager::isEnabled('fof-gamification')`. The class can be loaded while the extension is disabled, but its table may not exist. `PointGrants` is new in 2.1: to support 2.0 as well, also check `class_exists(PointGrants::class)`.

### Links

[<img src="https://opencollective.com/fof/donate/button@2x.png?color=blue" height="25" />](https://opencollective.com/fof/donate)

- [Packagist](https://packagist.org/packages/fof/gamification)
- [GitHub](https://github.com/FriendsOfFlarum/gamification)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
