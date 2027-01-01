import app from 'flarum/forum/app';
import RealtimeExtend from 'ext:flarum/realtime/forum/extenders/Realtime';

export default function extendRealtime() {
  new RealtimeExtend().onDiscussionStreamEvent('voteMutation').extend(app, { name: 'fof-gamification', exports: {} });
}
