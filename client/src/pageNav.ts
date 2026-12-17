// Page navigation above the settings dialog, built like Archicad's (hierarchical UI_PAGE, AC 21+):
// ◀ previous page, ▶ next page, the back link to the parent page (greyed when the page has none) and the page
// button with icon and "TITLE..." that opens the list of pages (sub-pages indented).

import type { Dialog } from './types';
import { t } from './i18n';

const SVG = (body: string) => `<svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">${body}</svg>`;
const PREV = SVG('<path d="M11 2.5v11L3.5 8z"/>');
const NEXT = SVG('<path d="M5 2.5v11L12.5 8z"/>');
// back link: a page with lines and an arrow up to the parent
const UP = '<svg width="18" height="16" viewBox="0 0 18 16" fill="none" stroke="currentColor" stroke-width="1.2" aria-hidden="true">'
  + '<rect x="1.5" y="4.5" width="9" height="10" rx="1"/><path d="M3.5 7.5h5M3.5 9.5h5M3.5 11.5h3.5"/>'
  + '<path d="M9.5 6.5c3 0 5-1.6 5-4.5M12.4 3.3l2.1-1.8 1.8 2.1" stroke-linecap="round" stroke-linejoin="round"/></svg>';
const CHEVRON = '<svg width="10" height="10" viewBox="0 0 10 10" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m3.5 1.5 3.5 3.5-3.5 3.5"/></svg>';

export function renderPageNav(host: HTMLElement, dialog: Dialog | null, page: number, imageUrl: (name: string) => string, go: (page: number) => void): void {
  const pages = dialog ? Object.entries(dialog.pages).map(([id, p]) => ({ id: Number(id), ...p })).sort((a, b) => a.id - b.id) : [];
  host.hidden = pages.length < 2;
  if (host.hidden) {
    host.replaceChildren();
    return;
  }
  const at = Math.max(0, pages.findIndex(p => p.id === page));
  const cur = pages[at];
  const parent = pages.find(p => p.id === cur.parent);
  const depth = (id: number): number => {
    let d = 0;
    for (let p = pages.find(x => x.id === id); p && p.parent > 0 && d < 8; p = pages.find(x => x.id === p!.parent)) d++;
    return d;
  };
  const icon = (image: string | number | undefined): HTMLElement => {
    // shown once loaded: a picture that is not in the library leaves no gap (Archicad shows the title alone)
    const img = Object.assign(document.createElement('img'), { className: 'pg-ico', alt: '', hidden: true });
    img.onload = () => { img.hidden = false; };
    if (image !== undefined && image !== '' && image !== 0) img.src = imageUrl(String(image));
    return img;
  };
  const button = (cls: string, html: string, title: string, target: number | undefined) => {
    const b = Object.assign(document.createElement('button'), { type: 'button', className: `pg-btn ${cls}`, title, disabled: target === undefined });
    b.innerHTML = html;
    b.setAttribute('aria-label', title);
    if (target !== undefined) b.addEventListener('click', () => go(target));
    return b;
  };

  const sel = Object.assign(document.createElement('button'), { type: 'button', className: 'pg-sel', title: t('Seite wählen') });
  sel.setAttribute('aria-haspopup', 'menu');
  sel.append(icon(cur.image), Object.assign(document.createElement('span'), { className: 'pg-title', textContent: `${(cur.title || `Seite ${cur.id}`).trim()}...` }));
  sel.insertAdjacentHTML('beforeend', `<span class="pg-chev">${CHEVRON}</span>`);

  const list = Object.assign(document.createElement('div'), { className: 'pg-list', hidden: true });
  list.setAttribute('role', 'menu');
  for (const p of pages) {
    const item = Object.assign(document.createElement('button'), { type: 'button', className: 'pg-item' + (p.id === cur.id ? ' on' : '') });
    item.setAttribute('role', 'menuitem');
    item.style.paddingLeft = `${8 + 16 * depth(p.id)}px`;
    item.append(icon(p.image), Object.assign(document.createElement('span'), { textContent: (p.title || t('Seite {id}', { id: p.id })).trim() }));
    item.addEventListener('click', () => go(p.id));
    list.appendChild(item);
  }
  const close = (ev: Event) => {
    if (ev instanceof KeyboardEvent ? ev.key === 'Escape' : !wrap.contains(ev.target as Node)) {
      list.hidden = true;
      document.removeEventListener('pointerdown', close, true);
      document.removeEventListener('keydown', close, true);
    }
  };
  sel.addEventListener('click', () => {
    list.hidden = !list.hidden;
    if (!list.hidden) {
      document.addEventListener('pointerdown', close, true);
      document.addEventListener('keydown', close, true);
      list.querySelector<HTMLElement>('.on')?.scrollIntoView({ block: 'nearest' });
    }
  });
  const wrap = Object.assign(document.createElement('div'), { className: 'pg-menu' });
  wrap.append(sel, list);

  host.replaceChildren(
    button('pg-prev', PREV, t('Vorherige Seite'), pages[at - 1]?.id),
    button('pg-next', NEXT, t('Nächste Seite'), pages[at + 1]?.id),
    button('pg-up', UP, parent ? t('Zurück zu „{title}“', { title: parent.title.trim() }) : t('Keine übergeordnete Seite'), parent?.id),
    wrap,
  );
}
