import { extend } from 'flarum/common/extend';
import FormGroup from 'flarum/common/components/FormGroup';
import extractText from 'flarum/common/utils/extractText';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Component from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';

import AutoAssignedGroupsSetting from './components/AutoAssignedGroupsSetting';
import ExcludedGroupsSetting from './components/ExcludedGroupsSetting';
import ExcludedUsersSetting from './components/ExcludedUsersSetting';
import VoteIconSetting from './components/VoteIconSetting';

export interface SettingFieldAttrs extends ComponentAttrs {
  /** The setting's value as it will be saved. */
  value: Stream<string>;
  'aria-label'?: string;
}

/**
 * The field types this extension's settings use on top of core's, as `fof-gamification.<type>`.
 */
export default function addSettingFields() {
  const fields: Record<string, new () => Component<SettingFieldAttrs>> = {
    'vote-icon': VoteIconSetting,
    'excluded-users': ExcludedUsersSetting,
    'excluded-groups': ExcludedGroupsSetting,
    'auto-assigned-groups': AutoAssignedGroupsSetting,
  };

  extend(FormGroup.prototype, 'customFieldComponents', (items) => {
    Object.entries(fields).forEach(([type, Field]) => {
      items.add(`fof-gamification.${type}`, ({ label, help, bidi }: any): Mithril.Children => (
        <div className="Form-group">
          {label ? <label>{label}</label> : null}
          {help ? <div className="helpText">{help}</div> : null}
          <Field value={bidi} aria-label={label ? extractText(label) : undefined} />
        </div>
      ));
    });
  });
}
