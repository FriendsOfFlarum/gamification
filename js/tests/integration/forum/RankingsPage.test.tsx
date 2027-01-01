import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import RankingsPage from '../../../src/forum/components/RankingsPage';
import extend from '../../../src/forum/extend';

beforeAll(() => {
  bootstrapForum();
  app.bootExtensions({ 'fof-gamification': { extend } } as any);
  app.boot();
});

const entry = (position: number) => {
  const user = app.store.pushObject({ type: 'users', id: String(position), attributes: { username: `u${position}`, displayName: `u${position}`, slug: `u${position}` } } as any);

  return { id: () => `posts:all:${position}`, position: () => position, score: () => 100 - position, movement: () => null, user: () => user };
};

/** What the page shows when the viewer may see only the members in these positions. */
const board = async (positions: number[], more = false) => {
  app.forum.pushAttributes({ canViewRankingPage: true });
  const results: any = positions.map(entry);
  results.payload = { links: more ? { next: '#' } : {}, meta: { standing: null, highlights: [] } };
  jest.spyOn(app.store, 'find').mockResolvedValue(results);

  const page = mq(RankingsPage, { routeName: 'rankings' } as any);
  await new Promise((resolve) => setTimeout(resolve));
  page.redraw();

  return page;
};

it('puts only the first three places on the podium', async () => {
  const page = await board([2, 5, 87]);

  expect(page.find('.RankingsPage-podiumPlace')).toHaveLength(1);
  expect(page.find('.rankings tbody tr')).toHaveLength(2);
});

it('offers the next page when nobody on this one may be seen', async () => {
  const page = await board([], true);

  expect(page).toHaveElement('.rankings-loadmore .Button');
});
