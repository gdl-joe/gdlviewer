// Admin page (admin.html): collections of the viewer — create, upload (folder or ZIP), show/hide for visitors,
// delete, links and iframe code. Talks to the actions "admin-…" of api.php (server/src/Http/Admin.php).

import './fonts';
import { lang, t, translateDom } from './i18n';

translateDom(); // static texts of admin.html

const ENDPOINT = './api.php';
/** the server's messages in the interface language */
const LANG = lang === 'en' ? '&lang=en' : '';

interface FolderObject { id: string; name: string; folder: string }
interface Folder { id: string; title: string; visible: boolean; openSource: boolean; own: boolean; objects: number; list: FolderObject[] }

/** What the server takes: scripts, XML, pictures, text files of the libraries, ZIP — the rest stays on the computer. */
const ALLOWED = /\.(gdl|xml|png|jpe?g|gif|txt|zip)$/i;
/** per request below the server's 20 MB (base64 makes a third more) */
const BATCH = 12_000_000;

const $ = <T extends HTMLElement = HTMLElement>(sel: string) => document.querySelector(sel) as T;

let folders: Folder[] = [];
let embedSites: string[] = [];
/** false in the desktop app: the main folder is the user's own library (Finder/Explorer), only shown/hidden here */
let writable = true;
/**
 * Desktop app (window.gdlDesktop from desktop/preload.js): no links and no iframe code — the app's address
 * (127.0.0.1, a new port with every start) works only on this computer while the app runs (2026-11-09)
 */
const desktopApp = Boolean((window as unknown as { gdlDesktop?: unknown }).gdlDesktop);
let uploadTarget = '';

// theme as in the viewer (remembered there)
try {
  const t = localStorage.getItem('gdlweb.theme') ?? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  document.documentElement.dataset.theme = t === 'dark' ? 'dark' : 'light';
} catch { /* storage blocked */ }

async function call(action: string, body: Record<string, unknown> = {}): Promise<Record<string, unknown>> {
  const res = await fetch(`${ENDPOINT}?action=${action}${LANG}`, {
    method: 'POST',
    credentials: 'same-origin',
    // the header proves the request comes from this page (another site cannot send it)
    headers: { 'Content-Type': 'application/json', 'X-GDL-Admin': '1' },
    body: JSON.stringify(body),
  });
  const json = await res.json().catch(() => ({ ok: false, error: t('Server antwortet mit {status}', { status: res.status }) }));
  if (!res.ok || !json.ok) throw new Error(String(json.error ?? t('Server antwortet mit {status}', { status: res.status })));
  return json;
}

function message(el: HTMLElement, text: string, kind: 'ok' | 'err' | '' = ''): void {
  el.hidden = !text;
  el.textContent = text;
  el.className = `msg${kind ? ` ${kind}` : ''}`;
}

async function start(): Promise<void> {
  const res = await fetch(`${ENDPOINT}?action=admin-status${LANG}`, { credentials: 'same-origin' });
  const status = await res.json().catch(() => null);
  if (!res.ok || !status?.ok) {
    const off = $('#off');
    off.hidden = false;
    off.replaceChildren(Object.assign(document.createElement('h2'), { textContent: t('Verwaltung nicht verfügbar') }));
    off.append(Object.assign(document.createElement('p'), { className: 'hint', textContent: String(status?.error ?? t('Server antwortet mit {status}', { status: res.status })) }));
    return;
  }
  embedSites = Array.isArray(status.embed) ? status.embed : [];
  writable = status.writable !== false;
  $('#new-row').hidden = !writable;
  $('#links-card').hidden = desktopApp;
  $('#readonly-hint').hidden = writable;
  if (!status.loggedIn) {
    $('#login').hidden = false;
    $<HTMLInputElement>('#password').focus();
    return;
  }
  $('#logout').hidden = !status.password;
  $('#app').hidden = false;
  await reload();
}

$('#login form').addEventListener('submit', async e => {
  e.preventDefault();
  try {
    await call('admin-login', { password: $<HTMLInputElement>('#password').value });
    $('#login').hidden = true;
    await start();
  } catch (err) {
    message($('#login-msg'), err instanceof Error ? err.message : String(err), 'err');
  }
});

$('#logout').addEventListener('click', async () => {
  await call('admin-logout').catch(() => undefined);
  location.reload();
});

async function reload(): Promise<void> {
  folders = (await call('admin-folders')).folders as Folder[];
  renderFolders();
  renderLinkChoice();
}

// ---- collections

function renderFolders(): void {
  const host = $('#folders');
  host.replaceChildren(...folders.map(folderCard));
  if (!folders.length) host.append(Object.assign(document.createElement('p'), { className: 'hint', textContent: t('Noch keine Sammlung.') }));
}

function folderCard(f: Folder): HTMLElement {
  const card = document.createElement('div');
  card.className = 'folder';
  const head = document.createElement('div');
  head.className = 'folder-head';

  const title = Object.assign(document.createElement('input'), { type: 'text', className: 'title', value: f.title });
  title.setAttribute('aria-label', t('Name der Sammlung'));
  title.addEventListener('change', () => save(f, { title: title.value }));

  const meta = document.createElement('div');
  meta.className = 'meta';
  meta.append(Object.assign(document.createElement('span'), { className: 'mono', textContent: f.id }),
    document.createTextNode(` · ${t(f.objects === 1 ? '{n} Objekt' : '{n} Objekte', { n: f.objects })}`));
  const badge = Object.assign(document.createElement('span'), {
    className: `badge${f.own ? ' own' : ''}`,
    textContent: f.own ? t('Ordner auf dem Server') : t('aus dem Programmpaket'),
    title: f.own ? t('Inhalt liegt in bibliothek/ und wird hier verwaltet') : t('Kommt mit jedem Programm-Update; hier nur ein-/ausblenden'),
  });

  const visible = document.createElement('label');
  visible.className = 'switch';
  const vbox = Object.assign(document.createElement('input'), { type: 'checkbox', checked: f.visible });
  vbox.addEventListener('change', () => save(f, { visible: vbox.checked }));
  visible.append(vbox, document.createTextNode(t('für Besucher sichtbar')));

  head.append(title, meta, badge, visible);

  const tools = document.createElement('div');
  tools.className = 'folder-tools';
  const btn = (text: string, onClick: () => void, cls = '') => {
    const b = Object.assign(document.createElement('button'), { type: 'button', className: `btn small ${cls}`, textContent: text });
    b.addEventListener('click', onClick);
    return b;
  };
  const list = document.createElement('div');
  list.className = 'objects';
  list.hidden = true;
  // a collection of the program package: upload would make the folder the content and replace the package's objects
  if (writable && (f.own || f.objects === 0)) {
    tools.append(btn(t('Ordner hochladen …'), () => pickUpload(f.id, '#pick-dir')), btn(t('ZIP/Dateien hochladen …'), () => pickUpload(f.id, '#pick-files')));
  }
  tools.append(btn(t('Objekte ({n})', { n: f.list.length }), () => { list.hidden = !list.hidden; }));
  if (f.own) tools.append(btn(t('Neu einlesen'), () => sync(f.id)));
  if (!writable) {
    // desktop app: nothing to delete here
  } else if (f.own) {
    tools.append(btn(t('Sammlung löschen'), () => remove(f), 'danger'));
  } else if (f.objects === 0) {
    tools.append(btn(t('Sammlung löschen'), () => remove(f), 'danger'));
  }

  for (const o of f.list) {
    const row = document.createElement('div');
    row.className = 'obj';
    row.append(Object.assign(document.createElement('span'), { className: 'name', textContent: o.name }),
      Object.assign(document.createElement('span'), { className: 'path', textContent: o.folder }));
    if (!desktopApp) row.append(btn(t('Link'), () => chooseObjectLink(o.id)));
    if (f.own && writable) row.append(btn(t('Löschen'), () => removeObject(f, o), 'danger'));
    list.append(row);
  }
  if (!f.list.length) list.append(Object.assign(document.createElement('span'), { className: 'path', textContent: t('Keine Objekte.') }));

  card.append(head, tools, list);
  return card;
}

const folderMsg = () => $('#folder-msg');

async function save(f: Folder, changes: Partial<Pick<Folder, 'title' | 'visible'>>): Promise<void> {
  try {
    await call('admin-save', { id: f.id, ...changes });
    message(folderMsg(), t('„{title}“ gespeichert.', { title: changes.title ?? f.title }), 'ok');
    await reload();
  } catch (e) {
    message(folderMsg(), e instanceof Error ? e.message : String(e), 'err');
  }
}

async function remove(f: Folder): Promise<void> {
  if (!confirm(t('Sammlung „{title}“ mit ihrem Ordner und allen {n} Objekten löschen? Das lässt sich nicht rückgängig machen.', { title: f.title, n: f.objects }))) return;
  try {
    await call('admin-delete', { id: f.id });
    message(folderMsg(), t('„{title}“ gelöscht.', { title: f.title }), 'ok');
    await reload();
  } catch (e) {
    message(folderMsg(), e instanceof Error ? e.message : String(e), 'err');
  }
}

async function removeObject(f: Folder, o: FolderObject): Promise<void> {
  if (!confirm(t('Objekt „{name}“ aus „{title}“ löschen (seine Quelldateien auf dem Server)?', { name: o.name, title: f.title }))) return;
  try {
    await call('admin-delete-object', { id: f.id, object: o.id });
    message(folderMsg(), t('„{title}“ gelöscht.', { title: o.name }), 'ok');
    await reload();
  } catch (e) {
    message(folderMsg(), e instanceof Error ? e.message : String(e), 'err');
  }
}

async function sync(id: string): Promise<string> {
  const r = await call('admin-sync', { id });
  const text = `${t(String(r.status ?? ''))}${r.message ? ` – ${String(r.message)}` : ''}`;
  message(folderMsg(), t('Eingelesen: {text}', { text }), r.status === 'fehler' ? 'err' : 'ok');
  await reload();
  return text;
}

$('#new-btn').addEventListener('click', async () => {
  const input = $<HTMLInputElement>('#new-title');
  try {
    await call('admin-create', { title: input.value });
    message(folderMsg(), t('Sammlung „{title}“ angelegt – jetzt Objekte hochladen.', { title: input.value }), 'ok');
    input.value = '';
    await reload();
  } catch (e) {
    message(folderMsg(), e instanceof Error ? e.message : String(e), 'err');
  }
});

// ---- upload

function pickUpload(id: string, input: string): void {
  uploadTarget = id;
  $<HTMLInputElement>(input).click();
}

for (const sel of ['#pick-dir', '#pick-files']) {
  const input = $<HTMLInputElement>(sel);
  input.addEventListener('change', async () => {
    const files = [...(input.files ?? [])].filter(f => {
      const path = f.webkitRelativePath || f.name;
      return ALLOWED.test(path) && !/(^|\/)\./.test(path);
    });
    input.value = '';
    if (!files.length) {
      message(folderMsg(), t('Keine passenden Dateien (Quellen .gdl/.xml, Bilder, ZIP).'), 'err');
      return;
    }
    await upload(uploadTarget, files);
  });
}

async function upload(id: string, files: File[]): Promise<void> {
  const total = files.reduce((n, f) => n + f.size, 0);
  let sent = 0;
  let written = 0;
  const skipped: string[] = [];
  // the chosen folder is itself an object (scripts or HSF files directly inside): keep its name as the object's folder;
  // else (02_source, a folder of objects) its contents go into the collection
  const isObject = files.some(f => {
    const parts = f.webkitRelativePath.split('/');
    return parts.length === 2 && /^(\d-[A-Za-z0-9]+-Script\.gdl|Parameters\.xml|paramlist\.xml|libpartdata\.xml)$/i.test(parts[1]);
  });
  try {
    for (let i = 0; i < files.length;) {
      const batch: { path: string; data: string }[] = [];
      let size = 0;
      while (i < files.length && (batch.length === 0 || size + files[i].size <= BATCH)) {
        const f = files[i++];
        // a chosen folder sends its own name as the first part: "02_source/Wendel/…" → "Wendel/…"
        const rel = !f.webkitRelativePath ? f.name : isObject ? f.webkitRelativePath : f.webkitRelativePath.split('/').slice(1).join('/') || f.name;
        batch.push({ path: rel, data: await toBase64(f) });
        size += f.size;
      }
      sent += size;
      message(folderMsg(), t('Hochladen … {p} %', { p: Math.round((sent / total) * 100) }));
      const r = await call('admin-upload', { id, files: batch });
      written += Number(r.written ?? 0);
      skipped.push(...((r.skipped as string[]) ?? []));
    }
    const result = await sync(id);
    message(folderMsg(), t('{n} Datei(en) hochgeladen', { n: written })
      + (skipped.length ? t(', {n} übergangen ({list})', { n: skipped.length, list: skipped.slice(0, 5).join(', ') + (skipped.length > 5 ? ' …' : '') }) : '')
      + t('. Eingelesen: {r}', { r: result }), 'ok');
  } catch (e) {
    message(folderMsg(), t('Hochladen fehlgeschlagen: {e}', { e: e instanceof Error ? e.message : String(e) }), 'err');
  }
}

function toBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const r = new FileReader();
    r.onload = () => resolve(String(r.result).replace(/^data:[^,]*,/, ''));
    r.onerror = () => reject(r.error);
    r.readAsDataURL(file);
  });
}

// ---- links

const viewerBase = () => new URL('./', location.href).href;

function renderLinkChoice(): void {
  const checks = $('#pick-folders');
  const chosen = new Set([...checks.querySelectorAll<HTMLInputElement>('input:checked')].map(c => c.value));
  checks.replaceChildren(...folders.filter(f => f.objects > 0).map(f => {
    const l = document.createElement('label');
    l.className = 'switch';
    const c = Object.assign(document.createElement('input'), { type: 'checkbox', value: f.id, checked: chosen.has(f.id) });
    c.addEventListener('change', updateLinks);
    l.append(c, document.createTextNode(`${f.title}${f.visible ? '' : t(' (ausgeblendet)')}`));
    return l;
  }));
  const sel = $<HTMLSelectElement>('#pick-object');
  const current = sel.value;
  sel.replaceChildren(...folders.filter(f => f.list.length).map(f => {
    const g = Object.assign(document.createElement('optgroup'), { label: f.title });
    g.append(...f.list.map(o => new Option(o.name, o.id)));
    return g;
  }));
  if (current) sel.value = current;
  updateLinks();
}

function chooseObjectLink(id: string): void {
  $<HTMLInputElement>('input[name=kind][value=objekt]').checked = true;
  $<HTMLSelectElement>('#pick-object').value = id;
  updateLinks();
  $('#out-link').scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function updateLinks(): void {
  const kind = $<HTMLInputElement>('input[name=kind]:checked').value;
  $('#pick-folders').hidden = kind !== 'ordner';
  $('#pick-object').hidden = kind !== 'objekt';
  $('#pick-label').textContent = kind === 'ordner' ? t('Sammlungen') : t('Objekt');
  const q = new URLSearchParams();
  if (kind === 'ordner') {
    const ids = [...document.querySelectorAll<HTMLInputElement>('#pick-folders input:checked')].map(c => c.value);
    if (ids.length) q.set('ordner', ids.join(','));
  } else if ($<HTMLSelectElement>('#pick-object').value) {
    q.set('id', $<HTMLSelectElement>('#pick-object').value);
  }
  const ui = $<HTMLSelectElement>('#ui').value;
  if (ui) q.set('ui', ui);
  const url = viewerBase() + (q.toString() ? `?${q.toString().replace(/%2C/g, ',')}` : '');
  $<HTMLTextAreaElement>('#out-link').value = url;
  $<HTMLAnchorElement>('#open-link').href = url;
  $<HTMLTextAreaElement>('#out-iframe').value = `<iframe src="${url}" width="100%" height="640" style="border:0" allow="fullscreen" loading="lazy" title="GDL Web Viewer"></iframe>`;
  $('#embed-hint').textContent = embedSites.length
    ? t('Einbetten erlaubt auf: {sites} – weitere Seiten in config.json „embed“ eintragen.', { sites: embedSites.join(', ').replace(/https:\/\//g, '') })
    : t('Einbetten ist auf diesem Server nur auf der eigenen Seite erlaubt – fremde Seiten in config.json „embed“ eintragen.');
}

document.querySelectorAll<HTMLInputElement>('input[name=kind]').forEach(r => r.addEventListener('change', updateLinks));
$('#pick-object').addEventListener('change', updateLinks);
$('#ui').addEventListener('change', updateLinks);
document.querySelectorAll<HTMLButtonElement>('[data-copy]').forEach(b => b.addEventListener('click', async () => {
  const area = $<HTMLTextAreaElement>(`#${b.dataset.copy}`);
  try {
    await navigator.clipboard.writeText(area.value);
  } catch {
    area.select();
    document.execCommand('copy');
  }
  b.textContent = t('Kopiert');
  setTimeout(() => { b.textContent = t('Kopieren'); }, 1500);
}));

void start();
