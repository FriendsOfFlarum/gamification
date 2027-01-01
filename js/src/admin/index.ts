import app from 'flarum/admin/app';
import addSettingFields from './addSettingFields';

export { default as extend } from './extend';

app.initializers.add('fof-gamification', () => {
  addSettingFields();
});
