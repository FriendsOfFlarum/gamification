import Component from 'flarum/common/Component';
import GroupSelector from 'flarum/common/components/GroupSelector';
import Group from 'flarum/common/models/Group';
import parseSetting from '../utils/parseSetting';
import type { SettingFieldAttrs } from '../addSettingFields';

/**
 * Picks the groups whose members are kept off the leaderboard.
 */
export default class ExcludedGroupsSetting extends Component<SettingFieldAttrs> {
  view() {
    return (
      <GroupSelector
        multiple
        aria-label={this.attrs['aria-label']}
        // Everyone is a guest or a member, so excluding those would empty the leaderboard.
        exclude={[Group.GUEST_ID, Group.MEMBER_ID]}
        value={parseSetting<number>(this.attrs.value()).map(String)}
        onchange={(ids: string[]) => this.attrs.value(JSON.stringify(ids.map(Number)))}
      />
    );
  }
}
