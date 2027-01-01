import Component from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import Rank from '../../common/models/Rank';
type RankData = {
    points: string | number;
    name: string;
    color: string;
};
/**
 * Adds, edits and removes ranks. They are records of their own rather than a
 * setting, so each change is saved as it is made.
 */
export default class RankList extends Component {
    protected newRank: RankData;
    /** What has been typed but not saved yet, by rank ID: a redraw would reset the fields otherwise. */
    protected drafts: Record<string, Partial<RankData>>;
    protected loading: boolean;
    /** One at a time: each response replaces the whole rank. */
    protected saving: Promise<unknown>;
    view(): JSX.Element;
    protected rankItems(rank: Rank): ItemList<Mithril.Children>;
    protected newRankItems(): ItemList<Mithril.Children>;
    protected fields(rank: RankData, update: (changes: Partial<RankData>) => void, commit?: (key: keyof RankData) => void): ItemList<Mithril.Children>;
    protected save(rank: Rank, key: keyof RankData): void;
    protected delete(rank: Rank): void;
    protected add(): void;
    protected ranks(): Rank[];
    protected emptyRank(): RankData;
    protected trans(key: string, parameters?: {}): any[];
}
export {};
