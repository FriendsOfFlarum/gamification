import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import extend from '../../../src/admin/extend';
import parseSetting from '../../../src/admin/utils/parseSetting';

const ID = 'fof-gamification';

const settingKeys = () =>
  (app.registry.getSettings(ID) ?? []).flatMap((setting) => (typeof setting === 'function' ? [] : [setting.setting.replace(`${ID}.`, '')]));

const settingsIn = (tab: string) => {
  const sections = app.registry
    .getSections(ID)
    .filter((section) => section.tab === tab)
    .map((section) => section.id);

  return (app.registry.getSettings(ID) ?? []).filter((setting) => sections.includes(setting.section!));
};

beforeAll(() => {
  bootstrapAdmin();
  app.bootExtensions({ [ID]: { extend } } as any);
  app.boot();
});

it('puts every setting on a tab', () => {
  const tabs = app.registry.getTabs(ID).map((tab) => tab.id);

  expect(tabs).toEqual(['voting', 'leaderboard', 'rewards']);
  expect(tabs.flatMap(settingsIn)).toHaveLength(app.registry.getSettings(ID)!.length - 1);
});

it('saves the automatic groups under the key the job reads', () => {
  expect(settingKeys()).toContain('autoAssignedGroups');
});

it('only offers to convert likes where flarum/likes is installed', () => {
  expect(app.registry.getSections(ID).map((section) => section.id)).not.toContain('likes');
});

it.each([
  ['[1,2]', [1, 2]],
  ['', []],
  [undefined, []],
  ['admin, user1', []],
  ['{"a":1}', []],
])('reads the list setting %p as %p', (value, expected) => {
  expect(parseSetting(value)).toEqual(expected);
});
