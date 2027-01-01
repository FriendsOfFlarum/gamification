import Page, { IPageAttrs } from 'flarum/common/components/Page';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type User from 'flarum/common/models/User';
import type LeaderboardEntry from '../../common/models/LeaderboardEntry';
interface MetricOption {
    key: string;
    label: string;
    supportsPeriods: boolean;
}
/**
 * The leaderboard.
 *
 * Reads a dedicated endpoint rather than a sorted list of users: the ranking
 * is computed, so an entry's score and position belong to the metric and
 * period being asked for rather than to the person.
 */
export default class RankingsPage extends Page<IPageAttrs> {
    protected entries: LeaderboardEntry[];
    protected limit: number;
    /** Not the number of entries: members the viewer may not see are left out of them. */
    protected offset: number;
    protected loading: boolean;
    protected loadingMore: boolean;
    protected jumping: boolean;
    protected hasMore: boolean;
    protected metric: string;
    protected period: string;
    /** Where the viewer stands, or null if they are not on the board. */
    protected standing: {
        position: number;
        score: number;
        toNext: number | null;
    } | null;
    /** People worth calling out beyond the top three. */
    protected highlights: Record<string, {
        displayName: string;
        avatarUrl: string | null;
        slug: string;
        score?: number;
        places?: number;
        days?: number;
    }>;
    oninit(vnode: Mithril.Vnode<IPageAttrs, this>): void;
    oncreate(vnode: Mithril.VnodeDOM<IPageAttrs, this>): void;
    protected metrics(): MetricOption[];
    protected periods(): string[];
    protected currentMetric(): MetricOption | undefined;
    protected load(): Promise<void | import("flarum/common/Store").ApiResponsePlural<LeaderboardEntry>>;
    protected loadMore(): void;
    protected changeMetric(metric: string): void;
    protected changePeriod(period: string): void;
    /** The route's key includes its parameters, so this opens a new page, which loads itself. */
    protected updateRoute(): void;
    /**
     * Page forward until the viewer's own row is loaded, then scroll to it.
     *
     * Someone in 87th place would otherwise have to press "load more" four
     * times to find themselves, which is enough friction that most people will
     * not bother.
     */
    protected jumpToMe(): Promise<void>;
    protected controlItems(): ItemList<Mithril.Children>;
    /**
     * The selected period, phrased to sit inside a sentence.
     *
     * "this month" rather than "This month", because it is read as part of an
     * explanation rather than as the label on a control.
     */
    protected periodName(): string;
    /** The window an award is measured against — "last month", not "this month". */
    protected previousPeriodName(): string;
    /**
     * The sentence explaining what an award measures.
     */
    protected highlightHelp(key: string): Mithril.Children;
    protected highlightItems(): ItemList<Mithril.Children>;
    protected highlight(key: string, icon: string, value: Mithril.Children): Mithril.Children;
    /**
     * How wide an entry's bar should be, as a percentage.
     *
     * Scaled across the range actually on screen rather than against the
     * leader. The top three are on the podium, so measuring the list against a
     * score that is not in it squeezes every bar into the first third of the
     * track: on a board of 162 down to 66 against a leader of 339, everything
     * lands between 28% and 48% and the differences stop being visible.
     *
     * The floor keeps the last place a bar rather than a sliver, so it still
     * reads as a row with a value.
     */
    protected barWidth(entry: LeaderboardEntry): number;
    /**
     * The top three, given room to be the point of the page.
     *
     * A leaderboard exists to make first place feel worth having, and a table
     * renders the leader and the person in tenth identically. These are cards,
     * ordered second-first-third so the winner sits highest and in the middle
     * on a wide screen; the ordering is CSS, so they stack 1-2-3 when the row
     * will not fit.
     */
    protected podium(): Mithril.Children;
    /**
     * Which way somebody is going.
     *
     * The part of a leaderboard that stays winnable: climbing three places is
     * an achievement whoever is top, so it is worth more encouragement than the
     * position itself.
     */
    protected movement(entry: LeaderboardEntry): Mithril.Children;
    /** Everybody from fourth down. By position, as members the viewer may not see are missing. */
    protected listed(): LeaderboardEntry[];
    protected isViewer(user: User): boolean;
    protected rows(): Mithril.Children;
    /**
     * The position as an ordinal.
     *
     * Delegated to Intl so that every locale gets its own rule rather than
     * English suffixes being appended to numbers in languages that do not use
     * them.
     */
    protected ordinal(position: number): Mithril.Children;
    view(): JSX.Element;
}
export {};
