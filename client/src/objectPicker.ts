// Object choice with search: a button that looks like the select of the design opens a list with a
// search field (name and library, any case), grouped by library like the select. The hidden <select>
// stays the data source — everything that fills or reads it keeps working; choosing sets its value and
// fires its change event.
// Optional tree view (switch Liste | Baum, remembered in the browser): library → folder → object with
// the preview picture of the library part (embedded index 0 or made by make-previews.mjs, data-preview) or a placeholder.

import { imageUrl } from './api';
import { t } from './i18n';

const MODE_KEY = 'gdlweb.pickerMode';
const FOLDER_KEY = 'gdlweb.pickerFolder';

/** Placeholder for objects without a preview picture: a neutral box. */
const NO_PREVIEW = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"><path d="M12 3 4 7.5v9L12 21l8-4.5v-9L12 3Z"/><path d="M4 7.5 12 12l8-4.5M12 12v9"/></svg>';
const CHEVRON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6"/></svg>';

/** Lower case, umlauts as in file names (ü = ue …), so "tür" finds "Innentuer". */
function norm(s: string): string {
  return s.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss');
}

type Mode = 'list' | 'tree';

/** Folder node of the tree: sub folders and objects, in the order of the select (sorted by name). */
interface Folder {
  folders: Map<string, Folder>;
  objects: HTMLOptionElement[];
}

export function initObjectPicker(select: HTMLSelectElement): void {
  const wrap = document.createElement('div');
  wrap.className = 'obj-picker';
  const button = Object.assign(document.createElement('button'), { type: 'button', className: 'obj-button' });
  button.setAttribute('aria-haspopup', 'listbox');
  button.setAttribute('aria-expanded', 'false');
  button.innerHTML = '<span class="name"></span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>';
  const pop = document.createElement('div');
  pop.className = 'obj-pop';
  pop.hidden = true;
  const head = document.createElement('div');
  head.className = 'obj-head';
  const search = Object.assign(document.createElement('input'), { type: 'search', placeholder: t('Objekt suchen …') });
  search.setAttribute('aria-label', t('Objekt suchen'));
  const modes = document.createElement('div');
  modes.className = 'obj-modes';
  modes.setAttribute('role', 'group');
  modes.setAttribute('aria-label', t('Ansicht'));
  const modeButton = (m: Mode, text: string) => {
    const b = Object.assign(document.createElement('button'), { type: 'button', textContent: text });
    b.dataset.mode = m;
    b.addEventListener('mousedown', e => e.preventDefault()); // keep the focus in the search field
    b.addEventListener('click', () => setMode(m));
    return b;
  };
  modes.append(modeButton('list', t('Liste')), modeButton('tree', t('Baum')));
  // folder choice: all collections or one (shown only with several; the admin's link may name a few)
  const folderChoice = Object.assign(document.createElement('select'), { className: 'obj-folder' });
  folderChoice.setAttribute('aria-label', t('Ordner'));
  head.append(folderChoice, search, modes);
  const list = document.createElement('div');
  list.className = 'obj-list';
  list.setAttribute('role', 'listbox');
  pop.append(head, list);
  wrap.append(button, pop);
  select.after(wrap);
  select.hidden = true;
  select.tabIndex = -1;

  let active = -1;
  let rows: HTMLElement[] = [];
  let mode: Mode = 'list';
  try { mode = localStorage.getItem(MODE_KEY) === 'tree' ? 'tree' : 'list'; } catch { /* storage blocked */ }
  let folder = '';
  try { folder = localStorage.getItem(FOLDER_KEY) ?? ''; } catch { /* storage blocked */ }
  /** The collections (optgroups of the select) as choices; a remembered one that is gone counts as "all". */
  const fillFolders = () => {
    const names = [...select.children].filter((n): n is HTMLOptGroupElement => n instanceof HTMLOptGroupElement).map(g => g.label);
    folderChoice.hidden = names.length < 2;
    if (!names.includes(folder)) folder = '';
    folderChoice.replaceChildren(new Option(t('Alle Ordner'), ''), ...names.map(n => new Option(n, n)));
    folderChoice.value = folder;
  };
  folderChoice.addEventListener('change', () => {
    folder = folderChoice.value;
    try { localStorage.setItem(FOLDER_KEY, folder); } catch { /* storage blocked: for this page only */ }
    treeFilled = false;
    render();
    search.focus();
  });
  /** Collapsed tree nodes ("library" or "library/folder/…"); the branch of the current object opens on its own. */
  const collapsed = new Set<string>();
  let treeFilled = false;

  const label = () => {
    (button.querySelector('.name') as HTMLElement).textContent = select.selectedOptions[0]?.textContent ?? '';
  };
  // the selection follows every change of the select (filled anew, set by the live preview …)
  new MutationObserver(() => {
    label();
    wrap.hidden = select.hasAttribute('data-none');
    treeFilled = false;
  }).observe(select, { childList: true, subtree: true, attributes: true });
  select.addEventListener('change', label);

  /** Library groups of the select with their matching options. */
  const groups = (q: string) => [...select.children].filter(node => !folder || (node instanceof HTMLOptGroupElement && node.label === folder)).map(node => {
    const group = node instanceof HTMLOptGroupElement ? node.label : '';
    const opts = node instanceof HTMLOptGroupElement ? [...node.children] as HTMLOptionElement[] : [node as HTMLOptionElement];
    const hits = opts.filter(o => !q || norm(o.textContent ?? '').includes(q) || norm(group).includes(q) || norm(o.dataset.folder ?? '').includes(q));
    return { group, hits };
  }).filter(g => g.hits.length);

  const objectRow = (o: HTMLOptionElement, withPicture: boolean, depth = 0) => {
    const r = document.createElement('div');
    r.className = 'obj-row';
    r.setAttribute('role', 'option');
    r.dataset.value = o.value;
    if (withPicture) {
      r.classList.add('tree');
      r.style.setProperty('--depth', String(depth));
      const pic = document.createElement('span');
      pic.className = 'obj-thumb';
      if (o.dataset.preview) {
        const img = Object.assign(document.createElement('img'), { alt: '', loading: 'lazy', decoding: 'async' });
        img.addEventListener('error', () => { pic.innerHTML = NO_PREVIEW; });
        img.src = imageUrl(o.value, '@preview');
        pic.append(img);
      } else {
        pic.innerHTML = NO_PREVIEW;
      }
      const name = Object.assign(document.createElement('span'), { className: 'label', textContent: o.textContent ?? '' });
      r.append(pic, name);
    } else {
      r.textContent = o.textContent ?? '';
    }
    r.classList.toggle('current', o.value === select.value);
    r.addEventListener('mousedown', e => e.preventDefault()); // keep the focus in the search field
    r.addEventListener('click', () => choose(o.value));
    rows.push(r);
    return r;
  };

  const renderList = (q: string, out: HTMLElement[]) => {
    for (const { group, hits } of groups(q)) {
      if (group) out.push(Object.assign(document.createElement('div'), { className: 'obj-group', textContent: group }));
      for (const o of hits) out.push(objectRow(o, false));
    }
  };

  /** Library → folders → objects; while searching every branch with hits is open. */
  const renderTree = (q: string, out: HTMLElement[]) => {
    const all = groups(q);
    // first opening: everything collapsed except the branch of the current object (one library: open)
    if (!treeFilled) {
      collapsed.clear();
      const cur = select.selectedOptions[0];
      const curGroup = cur?.parentElement instanceof HTMLOptGroupElement ? cur.parentElement.label : '';
      const curFolder = cur?.dataset.folder ?? '';
      for (const { group, hits } of groups('')) {
        if (all.length > 1 && group !== curGroup) collapsed.add(group);
        for (const o of hits) {
          const parts = (o.dataset.folder ?? '').split('/').filter(Boolean);
          for (let i = 1; i <= parts.length; i++) {
            const p = parts.slice(0, i).join('/');
            const onPath = group === curGroup && (curFolder === p || curFolder.startsWith(`${p}/`));
            if (!onPath) collapsed.add(`${group}/${p}`);
          }
        }
      }
      treeFilled = true;
    }
    const branch = (key: string, title: string, depth: number, count: number) => {
      const open = !!q || !collapsed.has(key);
      const b = document.createElement('div');
      b.className = 'obj-branch' + (depth === 0 ? ' lib' : '');
      b.style.setProperty('--depth', String(depth));
      b.setAttribute('aria-expanded', String(open));
      b.innerHTML = CHEVRON;
      b.append(Object.assign(document.createElement('span'), { className: 'label', textContent: title }),
        Object.assign(document.createElement('span'), { className: 'count', textContent: String(count) }));
      b.addEventListener('mousedown', e => e.preventDefault());
      b.addEventListener('click', () => {
        if (q) return; // searching: everything with hits stays open
        if (collapsed.has(key)) collapsed.delete(key); else collapsed.add(key);
        render();
      });
      out.push(b);
      return open;
    };
    const size = (n: Folder): number => n.objects.length + [...n.folders.values()].reduce((s, f) => s + size(f), 0);
    const walk = (n: Folder, key: string, depth: number) => {
      for (const [name, f] of [...n.folders].sort(([a], [b]) => a.localeCompare(b, 'de'))) {
        const k = `${key}/${name}`;
        if (branch(k, name, depth, size(f))) walk(f, k, depth + 1);
      }
      for (const o of n.objects) out.push(objectRow(o, true, depth));
    };
    for (const { group, hits } of all) {
      const root: Folder = { folders: new Map(), objects: [] };
      for (const o of hits) {
        let n = root;
        for (const part of (o.dataset.folder ?? '').split('/').filter(Boolean)) {
          if (!n.folders.has(part)) n.folders.set(part, { folders: new Map(), objects: [] });
          n = n.folders.get(part)!;
        }
        n.objects.push(o);
      }
      // one library without a title (embedded, single library): no library level
      if (!group) walk(root, '', 0);
      else if (branch(group, group, 0, hits.length)) walk(root, group, 1);
    }
  };

  const render = () => {
    const q = norm(search.value.trim());
    const out: HTMLElement[] = [];
    rows = [];
    list.classList.toggle('tree', mode === 'tree');
    pop.classList.toggle('tree', mode === 'tree');
    for (const b of modes.children) b.setAttribute('aria-pressed', String((b as HTMLElement).dataset.mode === mode));
    if (mode === 'tree') renderTree(q, out); else renderList(q, out);
    if (!rows.length && !out.length) out.push(Object.assign(document.createElement('div'), { className: 'obj-empty', textContent: t('Kein Objekt gefunden.') }));
    list.replaceChildren(...out);
    setActive(Math.max(0, rows.findIndex(r => r.classList.contains('current'))));
  };

  const setMode = (m: Mode) => {
    if (m === mode) return;
    mode = m;
    try { localStorage.setItem(MODE_KEY, m); } catch { /* storage blocked: for this page only */ }
    render();
    search.focus();
  };

  const setActive = (i: number) => {
    rows[active]?.classList.remove('active');
    active = rows.length ? Math.min(Math.max(i, 0), rows.length - 1) : -1;
    const r = rows[active];
    if (r) {
      r.classList.add('active');
      r.scrollIntoView({ block: 'nearest' });
    }
  };

  const open = (on: boolean) => {
    pop.hidden = !on;
    button.setAttribute('aria-expanded', String(on));
    if (on) {
      fillFolders();
      search.value = '';
      treeFilled = false; // the tree opens at the current object again
      render();
      search.focus();
    }
  };

  const choose = (value: string) => {
    open(false);
    button.focus();
    if (value === select.value) return;
    select.value = value;
    select.dispatchEvent(new Event('change'));
  };

  button.addEventListener('click', () => open(pop.hidden));
  search.addEventListener('input', render);
  search.addEventListener('keydown', e => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
    else if (e.key === 'Enter') { e.preventDefault(); const r = rows[active]; if (r?.dataset.value) choose(r.dataset.value); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); open(false); button.focus(); }
  });
  document.addEventListener('mousedown', e => {
    if (!pop.hidden && !wrap.contains(e.target as Node)) open(false);
  });
  label();
}
