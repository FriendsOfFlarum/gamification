import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import mq from 'mithril-query';
import ConvertLikes from '../../../src/admin/components/ConvertLikes';
import extend from '../../../src/admin/extend';

beforeAll(() => {
  bootstrapAdmin();
  app.data['fof-gamification.canConvertLikes'] = true;
  app.bootExtensions({ 'fof-gamification': { extend } } as any);
  app.boot();
});

it('is offered where there are likes', () => {
  expect(app.registry.getSections('fof-gamification').map((section) => section.id)).toContain('likes');
});

it.each([
  [undefined, 1],
  ['converting', 0],
  ['0', 0],
  ['12', 0],
])('with the status %p it shows %p buttons', (status, buttons) => {
  app.data.settings['fof-gamification.convertedLikes'] = status as string;

  expect(mq(ConvertLikes).find('button')).toHaveLength(buttons);
});
