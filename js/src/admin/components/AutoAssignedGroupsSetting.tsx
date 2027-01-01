import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import GroupSelector from 'flarum/common/components/GroupSelector';
import Group from 'flarum/common/models/Group';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import parseSetting from '../utils/parseSetting';
import type { SettingFieldAttrs } from '../addSettingFields';

interface Rule {
  groupId?: number;
  minPoints?: number;
  maxPoints?: number;
}

/**
 * The groups members join and leave as their points change.
 */
export default class AutoAssignedGroupsSetting extends Component<SettingFieldAttrs> {
  protected newRule: Rule = {};

  view() {
    const rules = this.rules();

    return (
      <div className="AutoAssignedGroupsSetting">
        <table className="AutoAssignedGroupsSetting-rules">
          <thead>
            <tr>
              <th scope="col">{this.trans('column.group')}</th>
              <th scope="col">{this.trans('column.minPoints')}</th>
              <th scope="col">{this.trans('column.maxPoints')}</th>
              <th aria-hidden="true"></th>
            </tr>
          </thead>
          <tbody>
            {[
              ...rules.map((rule, index) =>
                this.row(
                  index,
                  rule,
                  (changes) => this.save(rules.map((other, i) => (i === index ? { ...other, ...changes } : other))),
                  <Button
                    className="Button Button--icon"
                    icon="fas fa-times"
                    aria-label={extractText(this.trans('delete'))}
                    onclick={() => this.save(rules.filter((_, i) => i !== index))}
                  />
                )
              ),
              // Keyed by its place, so that once added it stays as the rule and a blank row follows.
              this.row(
                rules.length,
                this.newRule,
                (changes) => Object.assign(this.newRule, changes),
                <Button
                  className="Button Button--icon"
                  icon="fas fa-plus"
                  aria-label={extractText(this.trans('add'))}
                  disabled={!this.newRule.groupId}
                  onclick={this.add.bind(this)}
                />
              ),
            ]}
          </tbody>
        </table>
      </div>
    );
  }

  protected row(key: number, rule: Rule, update: (changes: Rule) => void, action: Mithril.Children): Mithril.Children {
    return (
      <tr key={key}>
        <td>
          <GroupSelector
            aria-label={extractText(this.trans('column.group'))}
            placeholder={extractText(this.trans('choose'))}
            // Member and Guest can't be assigned, and a rule on Admin could take every admin's access away.
            exclude={[Group.ADMINISTRATOR_ID, Group.MEMBER_ID, Group.GUEST_ID]}
            value={String(rule.groupId ?? '')}
            onchange={(id: string) => update({ groupId: Number(id) })}
          />
        </td>
        {(['minPoints', 'maxPoints'] as const).map((key) => (
          <td>
            <input
              className="FormControl"
              type="number"
              aria-label={extractText(this.trans(`column.${key}`))}
              value={rule[key] ?? ''}
              oninput={(e: InputEvent) => {
                const { value } = e.target as HTMLInputElement;

                update({ [key]: value === '' ? undefined : Number(value) });
              }}
            />
          </td>
        ))}
        <td>{action}</td>
      </tr>
    );
  }

  protected add() {
    this.save([...this.rules(), this.newRule]);
    this.newRule = {};
  }

  protected rules(): Rule[] {
    return parseSetting<Rule>(this.attrs.value());
  }

  protected save(rules: Rule[]) {
    this.attrs.value(JSON.stringify(rules));
  }

  protected trans(key: string) {
    return app.translator.trans(`fof-gamification.admin.page.groups.${key}`);
  }
}
