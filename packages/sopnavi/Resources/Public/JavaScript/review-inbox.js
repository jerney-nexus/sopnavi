import Notification from '@typo3/backend/notification.js';
import ModuleMenu from '@typo3/backend/module-menu.js';
import { ModuleUtility } from '@typo3/backend/module.js';

const inbox = document.getElementById('sopnavi-review-inbox');
const badge = document.getElementById('sopnavi-review-unread');

if (inbox && badge) {
  const items = inbox.querySelector('[data-items]');
  const more = inbox.querySelector('[data-more]');
  let unread = null;
  let oldest = 0;
  let browsingHistory = false;

  async function load(append = false, countOnly = false) {
    const url = new URL(inbox.dataset.list, window.location.href);
    if (append) url.searchParams.set('before', oldest);
    const response = await fetch(url, { credentials: 'same-origin' });
    if (!response.ok) throw new Error('Benachrichtigungen konnten nicht geladen werden.');
    const data = await response.json();
    if (unread !== null && data.unread > unread) {
      Notification.info('SOPNavi', 'Sie haben neue Benachrichtigungen.');
    }
    unread = data.unread;
    badge.textContent = String(unread);
    badge.hidden = unread === 0;
    if (countOnly) return;
    browsingHistory = append;
    if (!append) items.replaceChildren();
    for (const item of data.items) {
      const row = document.createElement('div');
      row.className = 'border-bottom py-2';
      const label = document.createElement('div');
      label.textContent = item.event_type === 'published' ? 'Veröffentlicht'
        : item.event_type === 'returned' ? 'Zur Korrektur zurückgegeben' : 'Zur Prüfung eingereicht';
      const title = document.createElement(item.url ? 'a' : 'div');
      title.textContent = item.document_title;
      if (item.url) {
        title.href = item.url;
        if (item.event_type === 'published') {
          title.target = '_blank';
          title.rel = 'noopener noreferrer';
        } else if (['review', 'returned'].includes(item.event_type) && ModuleUtility.getFromName('workspaces_publish').link) {
          title.addEventListener('click', event => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const page = new URL(item.url, window.location.href).searchParams.get('id');
            ModuleMenu.App.showModule('workspaces_publish', page ? new URLSearchParams({ id: page }).toString() : '');
          });
        }
      }
      if (!Number(item.read_at)) title.style.fontWeight = 'bold';
      const date = document.createElement('small');
      date.textContent = new Date(Number(item.created_at) * 1000).toLocaleString('de-CH');
      row.append(label, title, date);
      if (item.comment) {
        const comment = document.createElement('div');
        comment.style.whiteSpace = 'pre-wrap';
        comment.textContent = item.comment;
        row.append(comment);
      }
      if (!Number(item.read_at)) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-default d-block';
        button.textContent = 'Als gelesen markieren';
        button.addEventListener('click', async () => {
          try {
            const body = new URLSearchParams({ id: String(item.uid) });
            const result = await fetch(inbox.dataset.read, { method: 'POST', body, credentials: 'same-origin' });
            if (!result.ok) throw new Error('Benachrichtigung konnte nicht markiert werden.');
            if (browsingHistory) {
              title.style.fontWeight = '';
              button.remove();
            }
            await load(false, browsingHistory);
          } catch (error) {
            Notification.error('Review', error.message);
          }
        });
        row.append(button);
      }
      items.append(row);
      oldest = Number(item.uid);
    }
    if (!append && data.items.length === 0) items.textContent = 'Keine Benachrichtigungen.';
    more.hidden = !data.more;
  }

  more.addEventListener('click', () => load(true).catch(error => Notification.error('Review', error.message)));
  load().catch(error => Notification.error('Review', error.message));
  window.setInterval(() => load(false, browsingHistory).catch(error => Notification.error('Review', error.message)), 30000);
}
