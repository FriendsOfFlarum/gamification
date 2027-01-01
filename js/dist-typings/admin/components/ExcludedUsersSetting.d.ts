import Component from 'flarum/common/Component';
import User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import type { SettingFieldAttrs } from '../addSettingFields';
/**
 * Picks the users who should be kept off the leaderboard.
 *
 * The setting stores ids rather than names so that renaming a user does not
 * quietly stop excluding them. Ids are not something an admin can be expected
 * to type, so selection goes through the same search modal core uses.
 */
export default class ExcludedUsersSetting extends Component<SettingFieldAttrs> {
    /**
     * Users we have resolved from the stored ids, so their names can be shown.
     * Keyed by id, since the store may not have them loaded on first paint.
     */
    protected resolved: Record<string, User>;
    protected loading: boolean;
    oninit(vnode: Mithril.Vnode<SettingFieldAttrs, this>): void;
    protected ids(): string[];
    /**
     * Fetch any stored user we cannot already name.
     *
     * Ids can outlive the users they point at, so anyone who no longer exists is
     * dropped from the setting rather than left as an unnameable entry.
     */
    protected load(): void;
    protected setIds(ids: string[]): void;
    protected selectedUsers(): User[];
    protected choose(): void;
    view(): JSX.Element;
}
