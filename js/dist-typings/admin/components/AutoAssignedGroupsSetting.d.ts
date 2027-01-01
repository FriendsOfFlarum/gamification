import Component from 'flarum/common/Component';
import type Mithril from 'mithril';
import type { SettingFieldAttrs } from '../addSettingFields';
interface Rule {
    groupId?: number;
    minPoints?: number;
    maxPoints?: number;
}
export default class AutoAssignedGroupsSetting extends Component<SettingFieldAttrs> {
    protected newRule: Rule;
    view(): JSX.Element;
    protected row(key: number, rule: Rule, update: (changes: Rule) => void, action: Mithril.Children): Mithril.Children;
    protected add(): void;
    protected rules(): Rule[];
    protected save(rules: Rule[]): void;
    protected trans(key: string): string | any[];
}
export {};
