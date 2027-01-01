import Component from 'flarum/common/Component';
import type Mithril from 'mithril';
import type { SettingFieldAttrs } from '../addSettingFields';
/**
 * The name two Font Awesome icons share, such as `thumbs` for `thumbs-up` and
 * `thumbs-down`, with a preview of both.
 */
export default class VoteIconSetting extends Component<SettingFieldAttrs> {
    view(): JSX.Element;
    protected preview(icon: string, label: Mithril.Children): Mithril.Children;
    protected oninput(e: InputEvent): void;
}
