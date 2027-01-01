import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Tooltip from 'flarum/common/components/Tooltip';
import extractText from 'flarum/common/utils/extractText';
import User from 'flarum/common/models/User';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
import parseSetting from '../utils/parseSetting';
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
  protected resolved: Record<string, User> = {};
  protected loading = false;

  oninit(vnode: Mithril.Vnode<SettingFieldAttrs, this>) {
    super.oninit(vnode);

    this.load();
  }

  protected ids(): string[] {
    return parseSetting<number>(this.attrs.value()).map(String);
  }

  /**
   * Fetch any stored user we cannot already name.
   *
   * Ids can outlive the users they point at, so anyone who no longer exists is
   * dropped from the setting rather than left as an unnameable entry.
   */
  protected load(): void {
    const missing = this.ids().filter((id) => !this.resolved[id] && !app.store.getById<User>('users', id));

    this.ids().forEach((id) => {
      const user = app.store.getById<User>('users', id);
      if (user) this.resolved[id] = user;
    });

    if (!missing.length) return;

    this.loading = true;

    Promise.all(
      missing.map((id) =>
        app.store
          .find<User>('users', id)
          .then((user) => {
            if (user) this.resolved[id] = user;
          })
          .catch((error: RequestError) => {
            // Any other failure says nothing about the user, who stays excluded.
            if (error.status === 404) this.setIds(this.ids().filter((stored) => stored !== id));
          })
      )
    ).then(() => {
      this.loading = false;
      m.redraw();
    });
  }

  protected setIds(ids: string[]): void {
    this.attrs.value(JSON.stringify(ids.map((id) => parseInt(id, 10))));
  }

  protected selectedUsers(): User[] {
    return this.ids()
      .map((id) => this.resolved[id] ?? app.store.getById<User>('users', id))
      .filter((user): user is User => !!user);
  }

  view() {
    const selected = this.selectedUsers();

    return (
      <div className="ExcludedUsersSetting">
        {selected.length > 0 && (
          <div className="ExcludedUsersSetting-list Pill-list">
            {selected.map((user) => (
              <Tooltip text={extractText(app.translator.trans('fof-gamification.admin.page.rankings.excluded_users.remove'))}>
                <button
                  type="button"
                  className="Button Button--pill"
                  onclick={() => this.setIds(this.ids().filter((id) => id !== String(user.id())))}
                >
                  {user.displayName()}
                  <span aria-hidden="true"> &times;</span>
                </button>
              </Tooltip>
            ))}
          </div>
        )}

        <Button
          className="Button"
          disabled={this.loading}
          onclick={() =>
            app.modal.show(() => import('flarum/common/components/UserSelectionModal'), {
              selected: this.selectedUsers(),
              onsubmit: (users: User[]) => {
                const known = this.selectedUsers().map((user) => String(user.id()));
                const unresolved = this.ids().filter((id) => !known.includes(id));

                this.setIds([...unresolved, ...users.map((user) => String(user.id()))]);
                users.forEach((user) => {
                  this.resolved[String(user.id())] = user;
                });
                m.redraw();
              },
            })
          }
        >
          {app.translator.trans('fof-gamification.admin.page.rankings.excluded_users.select')}
        </Button>
      </div>
    );
  }
}
