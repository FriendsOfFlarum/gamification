import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';

/**
 * Starts turning the forum's likes into upvotes, which a job then does once.
 */
export default class ConvertLikes extends Component {
  protected loading = false;

  view() {
    const status = app.data.settings['fof-gamification.convertedLikes'];

    return (
      <div className="Form-group">
        <div className="helpText">{app.translator.trans('fof-gamification.admin.page.convert.help')}</div>
        {status === 'converting' ? (
          <p>{app.translator.trans('fof-gamification.admin.page.convert.converting')}</p>
        ) : Number(status) ? (
          <p>{app.translator.trans('fof-gamification.admin.page.convert.converted', { number: status })}</p>
        ) : (
          <Button className="Button" loading={this.loading} onclick={this.convert.bind(this)}>
            {app.translator.trans('fof-gamification.admin.page.convert.button')}
          </Button>
        )}
      </div>
    );
  }

  protected convert() {
    this.loading = true;

    app
      .request({ url: `${app.forum.attribute('apiUrl')}/fof/gamification/convert`, method: 'POST' })
      .then(() => {
        app.data.settings['fof-gamification.convertedLikes'] = 'converting';
      })
      .catch(() => {})
      .then(() => {
        this.loading = false;
        m.redraw();
      });
  }
}
