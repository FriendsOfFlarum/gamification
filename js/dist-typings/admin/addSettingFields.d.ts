import type { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
export interface SettingFieldAttrs extends ComponentAttrs {
    value: Stream<string>;
    'aria-label'?: string;
}
export default function addSettingFields(): void;
