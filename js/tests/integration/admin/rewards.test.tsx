import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import Stream from 'flarum/common/utils/Stream';
import mq from 'mithril-query';
import AutoAssignedGroupsSetting from '../../../src/admin/components/AutoAssignedGroupsSetting';
import ExcludedUsersSetting from '../../../src/admin/components/ExcludedUsersSetting';
import RankList from '../../../src/admin/components/RankList';
import extend from '../../../src/admin/extend';

beforeAll(() => {
  bootstrapAdmin();
  app.bootExtensions({ 'fof-gamification': { extend } } as any);
  app.boot();

  app.store.pushPayload({
    data: [
      { type: 'ranks', id: '1', attributes: { points: 10, name: 'Regular', color: '#00ff00' } },
      { type: 'ranks', id: '2', attributes: { points: 1, name: 'Newcomer', color: '#0000ff' } },
    ],
  } as any);
});

it('lists the ranks by points, with a blank row to add one', () => {
  const list = mq(RankList);
  const names = list.find('.RankList-name').map((input: any) => input.value);

  expect(names).toEqual(['Newcomer', 'Regular', '']);
});

it('keeps what is being typed in a rank through a redraw', () => {
  const list = mq(RankList);

  list.find('.RankList-name')[2].value = 'Expert';
  list.trigger('.RankList-row:last-child .RankList-name', 'input');
  list.redraw();

  expect(list.find('.RankList-name')[2].value).toBe('Expert');
});

it('lists the group rules, with a blank row to add one', () => {
  const value = Stream('[{"groupId":4,"minPoints":20}]');
  const setting = mq(AutoAssignedGroupsSetting, { value });

  expect(setting.find('tbody tr')).toHaveLength(2);
  expect(setting.find('tbody input').map((input: any) => input.value)).toEqual(['20', '', '', '']);
});

it('saves only the field that was changed', async () => {
  const save = jest.spyOn(app.store.getById('ranks', '2') as any, 'save').mockResolvedValue(undefined);
  const list = mq(RankList);

  list.find('.RankList-name')[0].value = 'Fresh';
  list.trigger('.RankList-name', 'change');

  await new Promise((resolve) => setTimeout(resolve));

  expect(save).toHaveBeenCalledWith({ name: 'Fresh' });
});

it.each([
  [404, '[]'],
  [500, '[7]'],
])('after a %i, the excluded users are %s', async (status, expected) => {
  jest.spyOn(app.store, 'find').mockRejectedValue({ status });
  const value = Stream('[7]');

  mq(ExcludedUsersSetting, { value });
  await new Promise((resolve) => setTimeout(resolve));

  expect(value()).toBe(expected);
});

it('keeps an excluded user it could not load, even when a search in the picker loads them', async () => {
  jest.spyOn(app.store, 'find').mockRejectedValue({ status: 500 });
  const show = jest.spyOn(app.modal, 'show').mockImplementation(() => Promise.resolve());
  const value = Stream('[7]');
  const setting = mq(ExcludedUsersSetting, { value });
  await new Promise((resolve) => setTimeout(resolve));
  setting.redraw();

  setting.click('.ExcludedUsersSetting > .Button');
  const user = (id: string) => app.store.pushObject({ type: 'users', id, attributes: { username: `user${id}`, displayName: `user${id}` } } as any);
  user('7');
  (show.mock.calls[0][1] as any).onsubmit([user('8')]);

  expect(value()).toBe('[7,8]');
});
