import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Icon from 'flarum/common/components/Icon';
import type Mithril from 'mithril';
import type { SettingFieldAttrs } from '../addSettingFields';

/**
 * The name two Font Awesome icons share, such as `thumbs` for `thumbs-up` and
 * `thumbs-down`, with a preview of both.
 */
export default class VoteIconSetting extends Component<SettingFieldAttrs> {
  view() {
    const name = this.attrs.value();

    return (
      <div className="VoteIconSetting">
        <input className="FormControl" value={name} aria-label={this.attrs['aria-label']} oninput={this.oninput.bind(this)} />
        {name ? (
          <div className="VoteIconSetting-preview">
            {this.preview(`fas fa-fw fa-${name}-up`, app.translator.trans('fof-gamification.admin.page.votes.icon_preview_upvote'))}
            {this.preview(`fas fa-fw fa-${name}-down`, app.translator.trans('fof-gamification.admin.page.votes.icon_preview_downvote'))}
          </div>
        ) : null}
      </div>
    );
  }

  protected preview(icon: string, label: Mithril.Children): Mithril.Children {
    return (
      <span>
        <Icon name={icon} /> {label}
      </span>
    );
  }

  protected oninput(e: InputEvent) {
    this.attrs.value((e.target as HTMLInputElement).value.trim());
  }
}
