import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import ColorPreviewInput from 'flarum/common/components/ColorPreviewInput';
import ItemList from 'flarum/common/utils/ItemList';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import Rank from '../../common/models/Rank';

type RankData = { points: string | number; name: string; color: string };

/**
 * Adds, edits and removes ranks. They are records of their own rather than a
 * setting, so each change is saved as it is made.
 */
export default class RankList extends Component {
  protected newRank: RankData = this.emptyRank();

  /** What has been typed but not saved yet, by rank ID: a redraw would reset the fields otherwise. */
  protected drafts: Record<string, Partial<RankData>> = {};

  protected loading = false;

  /** One at a time: each response replaces the whole rank. */
  protected saving: Promise<unknown> = Promise.resolve();

  view() {
    return (
      <div className="Form-group RankList">
        <div className="helpText">{this.trans('help.help')}</div>

        {this.ranks().map((rank) => (
          <div className="RankList-row" key={rank.id()}>
            {this.rankItems(rank).toArray()}
          </div>
        ))}

        <div className="RankList-row">{this.newRankItems().toArray()}</div>
      </div>
    );
  }

  protected rankItems(rank: Rank): ItemList<Mithril.Children> {
    const id = rank.id()!;

    const items = this.fields(
      { points: rank.points(), name: rank.name(), color: rank.color(), ...this.drafts[id] },
      (changes) => (this.drafts[id] = { ...this.drafts[id], ...changes }),
      (key) => this.save(rank, key)
    );

    items.add(
      'delete',
      <Button
        className="Button Button--icon"
        icon="fas fa-times"
        aria-label={extractText(this.trans('delete', { rank: rank.name() }))}
        onclick={() => this.delete(rank)}
      />
    );

    return items;
  }

  protected newRankItems(): ItemList<Mithril.Children> {
    const items = this.fields(this.newRank, (changes) => Object.assign(this.newRank, changes));

    items.add(
      'add',
      <Button
        className="Button Button--primary Button--icon"
        icon="fas fa-plus"
        aria-label={extractText(this.trans('add'))}
        loading={this.loading}
        disabled={this.newRank.points === '' || !this.newRank.name || !this.newRank.color}
        onclick={this.add.bind(this)}
      />
    );

    return items;
  }

  protected fields(rank: RankData, update: (changes: Partial<RankData>) => void, commit?: (key: keyof RankData) => void) {
    const items = new ItemList<Mithril.Children>();

    const field = (key: keyof RankData) => ({
      value: rank[key],
      placeholder: extractText(this.trans(`help.${key}`)),
      'aria-label': extractText(this.trans(`help.${key}`)),
      oninput: (e: InputEvent) => update({ [key]: (e.target as HTMLInputElement).value }),
      onchange: (e: { target: EventTarget | { value: string } | null }) => {
        update({ [key]: (e.target as HTMLInputElement).value });
        commit?.(key);
      },
    });

    items.add('points', <input className="FormControl RankList-points" type="number" min="0" {...field('points')} />, 30);
    items.add('name', <input className="FormControl RankList-name" {...field('name')} />, 20);
    items.add('color', <ColorPreviewInput className="RankList-color" {...field('color')} value={rank.color} />, 10);

    return items;
  }

  protected save(rank: Rank, key: keyof RankData) {
    const id = rank.id()!;
    const value = this.drafts[id]?.[key];

    this.saving = this.saving
      .then(() => rank.save({ [key]: value }))
      // The request's own error alert says what was wrong; the field goes back to what is saved.
      .catch(() => {})
      .then(() => {
        if (this.drafts[id]?.[key] === value) delete this.drafts[id]?.[key];
        m.redraw();
      });
  }

  protected delete(rank: Rank) {
    this.saving = this.saving
      .then(() => rank.delete())
      // The request's own error alert says what was wrong.
      .catch(() => {})
      .then(() => m.redraw());
  }

  protected add() {
    this.loading = true;

    app.store
      .createRecord<Rank>('ranks')
      .save(this.newRank)
      .then(() => (this.newRank = this.emptyRank()))
      // The request's own error alert says what was wrong.
      .catch(() => {})
      .then(() => {
        this.loading = false;
        m.redraw();
      });
  }

  protected ranks(): Rank[] {
    return app.store.all<Rank>('ranks').sort((a, b) => a.points() - b.points());
  }

  protected emptyRank(): RankData {
    return { points: '', name: '', color: '' };
  }

  protected trans(key: string, parameters = {}) {
    return app.translator.trans(`fof-gamification.admin.page.ranks.${key}`, parameters);
  }
}
