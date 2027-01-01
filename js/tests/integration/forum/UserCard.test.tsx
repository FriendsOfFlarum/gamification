import { makeUser } from '@flarum/jest-config/factory';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import UserCard from 'flarum/forum/components/UserCard';
import mq from 'mithril-query';
import addUserInfo from '../../../src/forum/addUserInfo';
import extend from '../../../src/forum/extend';

beforeAll(() => {
  bootstrapForum();
  app.bootExtensions({ 'fof-gamification': { extend } } as any);
  app.boot();
  addUserInfo();

  ['Newcomer', 'Helper', 'Legend'].forEach((name, i) => {
    app.store.pushObject({ type: 'ranks', id: String(i + 1), attributes: { name, color: '#123456', points: i * 10 } } as any);
  });
  app.store.pushObject({
    type: 'groups',
    id: '9',
    attributes: { nameSingular: 'Staff', namePlural: 'Staff', color: '#123456', icon: 'fas fa-star' },
  } as any);
});

const card = ({ ranks, groups = [], limit = 0 }: { ranks: number[]; groups?: number[]; limit?: number }) => {
  const linkage = (type: string, ids: number[]) => ({ data: ids.map((id) => ({ type, id: String(id) })) });

  app.forum.pushAttributes({ 'fof-gamification.rankAmt': limit });

  const user = app.store.pushObject(
    makeUser({
      id: '5',
      attributes: { slug: 'user5', points: 30 },
      relationships: { ranks: linkage('ranks', ranks), groups: linkage('groups', groups) },
    })
  );

  return mq(UserCard, { user } as any);
};

const rankNames = (page: any) => page.find('.UserCard-content > .UserCard-badges > .User-Rank').map((el: HTMLElement) => el.textContent);

it.each([
  ['with a group badge', [9], 1],
  ['without other badges', [], 0],
])('puts the ranks of a member %s in one badges list inside the content', (_, groups, badges) => {
  const page = card({ ranks: [1, 2, 3], groups });

  expect(page.find('.UserCard-badges')).toHaveLength(1);
  expect(page.find('.UserCard-badges .Badge')).toHaveLength(badges);
  expect(rankNames(page)).toEqual(['Legend', 'Helper', 'Newcomer']);

  page.redraw();
  expect(rankNames(page)).toHaveLength(3);
});

it('shows only as many of the newest ranks as the setting allows', () => {
  expect(rankNames(card({ ranks: [1, 2, 3], limit: 2 }))).toEqual(['Legend', 'Helper']);
});

it('adds no badges list for a member without ranks', () => {
  const page = card({ ranks: [] });

  expect(page).toHaveElement('.UserCard-content');
  expect(page).not.toHaveElement('.UserCard-badges');
});
