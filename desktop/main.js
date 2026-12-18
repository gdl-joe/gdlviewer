// GDL Viewer — the GDL Web Viewer as a desktop app: starts the viewer's PHP server (a static PHP comes with the app,
// no Herd/MAMP/Archicad needed) on a free local port and shows the viewer in a window. The user chooses a main folder;
// its collections (projects, subfolders — Storage\LibraryFolders) are read in a separate process
// (bin/sync-sources.php --ordner) with progress in the title bar and the dock, never inside a request of the viewer.
// The main folder is only read; settings and the imported objects live in the app's data folder.

const { app, BrowserWindow, Menu, dialog, ipcMain, shell } = require('electron');
const { execFile, spawn } = require('node:child_process');
const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');

const NAME = 'GDL Viewer';
const WIN = process.platform === 'win32';
const OS = WIN ? 'win' : process.platform === 'darwin' ? 'mac' : 'linux';
// packaged: resources of the app; development: the repository (server/, client/dist) and desktop/php-dist
const SERVER = app.isPackaged ? path.join(process.resourcesPath, 'app-server', 'server') : path.join(__dirname, '..', 'server');
const PHP = app.isPackaged
  ? path.join(process.resourcesPath, 'php', WIN ? 'php.exe' : 'php')
  : path.join(__dirname, 'php-dist', `${OS}-${process.arch}`, WIN ? 'php.exe' : 'php');
const DATA = app.getPath('userData');
const CONFIG = path.join(DATA, 'config.json');
const STORAGE = path.join(DATA, 'storage');
/** texture images taken from the installed Archicad (bin/import-textures.php --archicad), in addition to the Archicad 27 textures that come with the app (server/public/textures) */
const TEXTURES = path.join(DATA, 'texturen');
// licence files shipped next to the app (desktop/package.json extraResources), in development the repository
const LEGAL = app.isPackaged ? process.resourcesPath : path.join(__dirname, '..');
/** language of menus, dialogs and the viewer (ui.json; first start: the system's) */
const UI = path.join(DATA, 'ui.json');
let LANG = 'de';
const EN = {
  'Texturen aus Archicad': 'Textures from Archicad',
  'Keine neuen Texturen gefunden.': 'No new textures found.',
  '{n} Texturen aus Archicad übernommen': '{n} textures taken from Archicad',
  'Der interne Server wurde beendet (Code {code}).': 'The internal server stopped (code {code}).',
  'Der interne Server startet nicht.': 'The internal server does not start.',
  'lese ein {n}/{total}: {name}': 'reading {n}/{total}: {name}',
  'lese ein …': 'reading …',
  'geändert: {list} · Ansicht → Neu laden': 'changed: {list} · View → Reload',
  'Hauptordner wählen': 'Choose main folder',
  'Hauptordner wählen – jedes Projekt, jeder Unterordner und jedes Bibliothekspaket wird eine Sammlung in der Objektauswahl (Quellordner, HSF, Library-XML; GSM, LCF und .libpack mit dem LP_XMLConverter aus Archicad oder von Graphisoft). Ordner, deren Name mit „_“ beginnt, bleiben außen vor.':
    'Choose the main folder – every project, subfolder and library package becomes a collection in the object choice (source folders, HSF, library-part XML; GSM, LCF and .libpack with the LP_XMLConverter of Archicad or from Graphisoft). Folders whose name begins with “_” are left out.',
  'Als Hauptordner verwenden': 'Use as main folder',
  'Als Hauptordner verwenden?': 'Use as main folder?',
  '{dir}\n\nDie App liest dann alle Objekte dieses Ordners neu ein.': '{dir}\n\nThe app then reads all objects of this folder anew.',
  'Abbrechen': 'Cancel',
  'Bitte einen Ordner ablegen': 'Please drop a folder',
  'Ein abgelegter Ordner wird zum Hauptordner. Einzelne Dateien öffnet die App nicht.': 'A dropped folder becomes the main folder. The app does not open single files.',
  'Das ist bereits der Hauptordner.': 'This is the main folder already.',
  'Datei': 'File',
  'Hauptordner wählen …': 'Choose main folder …',
  'Hauptordner im Explorer zeigen': 'Show main folder in Explorer',
  'Hauptordner im Finder zeigen': 'Show main folder in Finder',
  'Jetzt neu einlesen': 'Read again now',
  'Texturen aus Archicad übernehmen': 'Take textures from Archicad',
  'LP_XMLConverter wählen …': 'Choose LP_XMLConverter …',
  'LP_XMLConverter wählen': 'Choose LP_XMLConverter',
  'LP_XMLConverter wählen – das Programm, seinen Ordner oder eine Archicad-App. Ohne Archicad: kostenlos bei Graphisoft (github.com/GRAPHISOFT/archicad-api-devkit, Releases).':
    'Choose the LP_XMLConverter – the program, its folder or an Archicad app. Without Archicad: free from Graphisoft (github.com/GRAPHISOFT/archicad-api-devkit, Releases).',
  'Converter verwenden': 'Use converter',
  'Kein LP_XMLConverter gefunden': 'No LP_XMLConverter found',
  '{path}\n\nBitte das Programm LP_XMLConverter wählen, seinen Ordner oder eine Archicad-App.': '{path}\n\nPlease choose the program LP_XMLConverter, its folder or an Archicad app.',
  'LP_XMLConverter eingetragen': 'LP_XMLConverter set',
  'Die Sammlungen werden neu eingelesen.': 'The collections are read again.',
  'LP_XMLConverter zurückgesetzt': 'LP_XMLConverter reset',
  'Die App nimmt wieder den Converter eines installierten Archicad, falls vorhanden. Die Sammlungen werden neu eingelesen.':
    'The app uses the converter of an installed Archicad again, if there is one. The collections are read again.',
  'Viewer': 'Viewer',
  'Sammlungen verwalten': 'Manage collections',
  'Beenden': 'Quit',
  'Fenster schließen': 'Close window',
  'Ansicht': 'View',
  'Neu laden': 'Reload',
  'Originalgröße': 'Actual size',
  'Vergrößern': 'Zoom in',
  'Verkleinern': 'Zoom out',
  'Vollbild': 'Full screen',
  'Entwicklerwerkzeuge': 'Developer tools',
  'Sprache / Language': 'Language / Sprache',
  'Hilfe': 'Help',
  'Anwenderhandbuch': 'User manual',
  'Datenordner der App zeigen': 'Show the app’s data folder',
  'Über {name}': 'About {name}',
  'Lizenz: GNU AGPL-3.0 – freie Software, Quelltext offen': 'License: GNU AGPL-3.0 – free software, open source',
  'Enthält PHP 8.4 (PHP License 3.01), Electron und Chromium. Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product. Einzelheiten: Hilfe → Lizenzen (GRAPHISOFT-PUBLIC-PERMISSIONS.pdf, NOTICE.md, LICENSE).':
    'Contains PHP 8.4 (PHP License 3.01), Electron and Chromium. Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product. Details: Help → Licenses (GRAPHISOFT-PUBLIC-PERMISSIONS.pdf, NOTICE.md, LICENSE).',
  'PHP fehlt: {path}': 'PHP missing: {path}',
  'Lizenzen': 'Licenses',
  'Graphisoft Public Permissions (PDF)': 'Graphisoft Public Permissions (PDF)',
  'Hinweise und Fremdkomponenten (NOTICE.md)': 'Notices and third-party components (NOTICE.md)',
  'Lizenz GNU AGPL-3.0 (LICENSE)': 'License GNU AGPL-3.0 (LICENSE)',
  'Datei fehlt: {path}': 'File missing: {path}',
};
const T = (de, vars = {}) => Object.entries(vars).reduce((s, [k, v]) => s.split(`{${k}}`).join(String(v)), LANG === 'en' ? (EN[de] ?? de) : de);
const viewerUrl = (page = '') => `${base}/${page}?lang=${LANG}`;

function setLanguage(l) {
  if (l !== 'de' && l !== 'en') return;
  LANG = l;
  try { fs.writeFileSync(UI, JSON.stringify({ lang: l })); } catch { /* data folder not writable: for this session */ }
  menu();
  aboutPanel();
}

/** check the main folder for new or changed files this often (stamps only — cheap when nothing changed) */
const RESCAN_MS = 30_000;

let server = null;
let sync = null;
let rescan = null;
let base = '';
let win = null;
let title = NAME;

function readConfig() {
  try {
    return JSON.parse(fs.readFileSync(CONFIG, 'utf8'));
  } catch {
    return {};
  }
}

/**
 * config.json of the server (Settings): the main folder, read only; settings of the collections in the data folder;
 * no reading inside requests (librarySync 0 — this process does it); admin page without password from this computer.
 * The "converter" (LP_XMLConverter chosen in the app or entered by hand) is kept unless one is passed (null: none).
 */
function writeConfig(library, converter = readConfig().converter) {
  fs.mkdirSync(DATA, { recursive: true });
  fs.writeFileSync(CONFIG, JSON.stringify({
    library, libraryWritable: false, librarySettings: path.join(DATA, 'sammlungen'), librarySync: 0, autoSync: 0,
    sources: [], upload: false, admin: { local: true },
    ...(typeof converter === 'string' && converter !== '' ? { converter } : {}),
  }, null, 2));
}

const phpEnv = () => ({ ...process.env, GDLWEB_CONFIG: CONFIG, GDLWEB_STORAGE: STORAGE, GDLWEB_TEXTURES: TEXTURES });

/**
 * Textures from the installed Archicad: images of its surface catalogue for the materials of the attribute table.
 * In the background; containers searched before are skipped (fast on every later start). The first time images
 * arrive the viewer reloads once so the 3D view shows them.
 */
function importTextures(again = false) {
  if (again) fs.rmSync(path.join(TEXTURES, '.quellen.json'), { force: true });
  const before = fs.existsSync(TEXTURES) ? fs.readdirSync(TEXTURES).filter(f => f.endsWith('.jpg')).length : 0;
  const p = spawn(PHP, ['-d', 'memory_limit=1024M', path.join(SERVER, 'bin', 'import-textures.php'), '--archicad'], {
    cwd: SERVER, env: phpEnv(), stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true,
  });
  let last = '';
  p.stdout.on('data', d => { last = String(d).trim().split('\n').pop() || last; });
  p.on('exit', () => {
    const after = fs.existsSync(TEXTURES) ? fs.readdirSync(TEXTURES).filter(f => f.endsWith('.jpg')).length : 0;
    if (after > before) {
      const note = `${NAME} – ${T('{n} Texturen aus Archicad übernommen', { n: after })}`;
      setTitle(note);
      win?.reload();
      setTimeout(() => { if (title === note) setTitle(NAME); }, 8000);
    } else if (again) {
      dialog.showMessageBox(win ?? undefined, { type: 'info', message: T('Texturen aus Archicad'), detail: last || T('Keine neuen Texturen gefunden.') });
    }
  });
}

/**
 * LP_XMLConverter for GSM, LCF and .libpack: the one of an installed Archicad is found by the server
 * (Storage\GsmConverter), any other one — e.g. the free download of Graphisoft (github.com/GRAPHISOFT/
 * archicad-api-devkit/releases), never shipped with the app (its licence forbids passing it on) — is chosen here
 * and written into config.json "converter". The program itself, its folder or an Archicad app may be chosen.
 */
function converterIn(chosen) {
  const exe = WIN ? 'LP_XMLConverter.exe' : 'LP_XMLConverter';
  const isFile = f => { try { return fs.statSync(f).isFile(); } catch { return false; } };
  if (isFile(chosen)) return chosen;
  return [
    path.join(chosen, exe),
    // LP_XMLConverter.app (up to Archicad 29) or Archicad 30.app
    path.join(chosen, 'Contents', 'MacOS', exe),
    // Archicad 29.app and older: inside its LP_XMLConverter.app
    path.join(chosen, 'Contents', 'MacOS', 'LP_XMLConverter.app', 'Contents', 'MacOS', exe),
  ].find(isFile) ?? null;
}

/** First line of the converter started without arguments ("LP_XMLConverter 30.0.0, build 3000 …"), null if it is none. */
function converterVersion(file) {
  return new Promise(resolve => {
    execFile(file, [], { timeout: 20_000, windowsHide: true }, (err, out) => {
      const first = String(out ?? '').trim().split('\n')[0] ?? '';
      resolve(!err && first.startsWith('LP_XMLConverter') ? first.trim() : null);
    });
  });
}

/** The converter the server uses now: the one chosen, else the newest of an installed Archicad, else null. */
function effectiveConverter() {
  return new Promise(resolve => {
    execFile(PHP, ['-r', 'require "vendor/autoload.php"; try { echo GdlWeb\\Storage\\GsmConverter::converter(); } catch (Throwable $e) {}'],
      { cwd: SERVER, env: phpEnv(), timeout: 20_000, windowsHide: true }, (err, out) => resolve(err ? null : String(out).trim() || null));
  });
}

async function converterState() {
  const configured = readConfig().converter;
  return { configured: typeof configured === 'string' && configured !== '' ? configured : null, effective: await effectiveConverter() };
}

/** A new converter (or none): the collections are read again from scratch — GSM that failed before may work now. */
async function setConverter(file) {
  await stopSync();
  const library = readConfig().library;
  writeConfig(library, file);
  if (!library) return;
  fs.rmSync(STORAGE, { recursive: true, force: true });
  fs.mkdirSync(STORAGE, { recursive: true });
  setTitle(`${NAME} – ${T('lese ein …')}`);
  win?.loadURL(viewerUrl());
  startSync(true);
}

async function chooseConverter() {
  const current = readConfig().converter;
  const r = await dialog.showOpenDialog(win ?? undefined, {
    title: T('LP_XMLConverter wählen'),
    message: T('LP_XMLConverter wählen – das Programm, seinen Ordner oder eine Archicad-App. Ohne Archicad: kostenlos bei Graphisoft (github.com/GRAPHISOFT/archicad-api-devkit, Releases).'),
    buttonLabel: T('Converter verwenden'),
    properties: WIN ? ['openFile'] : ['openFile', 'openDirectory'],
    ...(WIN ? { filters: [{ name: 'LP_XMLConverter', extensions: ['exe'] }] } : {}),
    defaultPath: typeof current === 'string' && current !== '' ? path.dirname(current) : app.getPath('downloads'),
  });
  if (r.canceled || !r.filePaths[0]) return;
  const file = converterIn(r.filePaths[0]);
  const version = file ? await converterVersion(file) : null;
  if (!file || !version) {
    await dialog.showMessageBox(win ?? undefined, { type: 'warning', message: T('Kein LP_XMLConverter gefunden'),
      detail: T('{path}\n\nBitte das Programm LP_XMLConverter wählen, seinen Ordner oder eine Archicad-App.', { path: r.filePaths[0] }) });
    return;
  }
  await setConverter(file);
  await dialog.showMessageBox(win ?? undefined, { type: 'info', message: T('LP_XMLConverter eingetragen'),
    detail: `${version}\n${file}\n\n${T('Die Sammlungen werden neu eingelesen.')}` });
}

async function resetConverter() {
  if (!readConfig().converter) return;
  await setConverter(null);
  await dialog.showMessageBox(win ?? undefined, { type: 'info', message: T('LP_XMLConverter zurückgesetzt'),
    detail: T('Die App nimmt wieder den Converter eines installierten Archicad, falls vorhanden. Die Sammlungen werden neu eingelesen.') });
}

function setTitle(t) {
  title = t;
  win?.setTitle(t);
}

function freePort() {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.unref();
    s.on('error', reject);
    s.listen(0, '127.0.0.1', () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });
}

async function startServer() {
  if (!fs.existsSync(PHP)) throw new Error(T('PHP fehlt: {path}', { path: PHP }));
  const port = await freePort();
  base = `http://127.0.0.1:${port}`;
  fs.mkdirSync(STORAGE, { recursive: true });
  server = spawn(PHP, ['-d', 'memory_limit=1024M', '-d', 'display_errors=0', '-S', `127.0.0.1:${port}`, path.join(SERVER, 'bin', 'dev-router.php')], {
    cwd: SERVER,
    // several requests at once (list, preview pictures, model); not available on Windows
    env: { ...phpEnv(), ...(WIN ? {} : { PHP_CLI_SERVER_WORKERS: '4' }) },
    stdio: 'ignore',
    windowsHide: true,
  });
  server.on('exit', code => {
    if (code !== null && code !== 0 && !app.isQuitting) dialog.showErrorBox(NAME, T('Der interne Server wurde beendet (Code {code}).', { code }));
  });
  for (let i = 0; i < 100; i++) {
    try {
      const r = await fetch(`${base}/api.php?action=health`);
      if (r.ok) return;
    } catch { /* not up yet */ }
    await new Promise(r => setTimeout(r, 100));
  }
  throw new Error(T('Der interne Server startet nicht.'));
}

/**
 * Read the collections of the main folder in a separate PHP process; progress in the title bar and the dock, the viewer
 * shows a banner and updates its object choice itself (api.php?action=sync-status).
 */
function startSync(first) {
  if (sync || !readConfig().library) return;
  const changed = [];
  sync = spawn(PHP, ['-d', 'memory_limit=2048M', path.join(SERVER, 'bin', 'sync-sources.php'), '--ordner', '--fortschritt', '--aufraeumen'], {
    cwd: SERVER, env: phpEnv(), stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true,
  });
  let buffer = '';
  sync.stdout.on('data', chunk => {
    buffer += chunk;
    for (let i = buffer.indexOf('\n'); i >= 0; i = buffer.indexOf('\n')) {
      const line = buffer.slice(0, i).trim();
      buffer = buffer.slice(i + 1);
      // "<n>/<total> beginnt <id> <title> |" when a collection begins, "<n>/<total> <status> <id> <title> | …" when done
      const m = /^(\d+)\/(\d+) (\S+) (\S+) (.*?) \|\s?(.*)$/.exec(line);
      if (m) {
        const [, n, total, status, , name] = m;
        if (status === 'aktualisiert') changed.push(name);
        if ((first || changed.length) && status === 'beginnt') {
          // the title names the collection being read, the bar counts those done
          win?.setProgressBar((Number(n) - 1) / Number(total));
          setTitle(`${NAME} – ${T('lese ein {n}/{total}: {name}', { n, total, name })}`);
        }

      } else if (line.startsWith('entfernt ')) {
        changed.push(line.slice(9));
      }
    }
  });
  sync.stderr.on('data', () => { /* messages of single objects: shown in the viewer's hints */ });
  sync.on('exit', () => {
    sync = null;
    win?.setProgressBar(-1);
    // the viewer follows on its own (sync-status: banner, object choice)
    if (first) {
      setTitle(NAME);
    } else {
      // the hint about changes stays until the viewer is reloaded
      if (changed.length) setTitle(`${NAME} – ${T('geändert: {list} · Ansicht → Neu laden', { list: changed.slice(0, 3).join(', ') + (changed.length > 3 ? ' …' : '') })}`);
      else if (!changedNote()) setTitle(NAME);
    }
    clearTimeout(rescan);
    rescan = setTimeout(() => startSync(false), RESCAN_MS);
  });
}

function stopSync() {
  clearTimeout(rescan);
  if (!sync) return Promise.resolve();
  return new Promise(resolve => {
    sync.once('exit', resolve);
    sync.kill();
  });
}

/** Choose the main folder in the system dialog. */
async function chooseFolder(first = false) {
  const r = await dialog.showOpenDialog(win ?? undefined, {
    title: T('Hauptordner wählen'),
    message: T('Hauptordner wählen – jedes Projekt, jeder Unterordner und jedes Bibliothekspaket wird eine Sammlung in der Objektauswahl (Quellordner, HSF, Library-XML; GSM, LCF und .libpack mit dem LP_XMLConverter aus Archicad oder von Graphisoft). Ordner, deren Name mit „_“ beginnt, bleiben außen vor.'),
    buttonLabel: T('Als Hauptordner verwenden'),
    properties: ['openDirectory'],
    defaultPath: readConfig().library,
  });
  if (r.canceled || !r.filePaths[0]) {
    if (first) app.quit();
    return;
  }
  await useFolder(r.filePaths[0]);
}

/** A folder dragged onto the window (preload.js) becomes the main folder — after a question, a drop is quickly done. */
async function dropFolder(dir) {
  let isDir = false;
  try { isDir = typeof dir === 'string' && path.isAbsolute(dir) && fs.statSync(dir).isDirectory(); } catch { /* gone */ }
  if (!isDir) {
    await dialog.showMessageBox(win ?? undefined, { type: 'info', message: T('Bitte einen Ordner ablegen'),
      detail: T('Ein abgelegter Ordner wird zum Hauptordner. Einzelne Dateien öffnet die App nicht.') });
    return;
  }
  if (dir === readConfig().library) {
    await dialog.showMessageBox(win ?? undefined, { type: 'info', message: T('Das ist bereits der Hauptordner.'), detail: dir });
    return;
  }
  const r = await dialog.showMessageBox(win ?? undefined, {
    type: 'question', message: T('Als Hauptordner verwenden?'),
    detail: T('{dir}\n\nDie App liest dann alle Objekte dieses Ordners neu ein.', { dir }),
    buttons: [T('Als Hauptordner verwenden'), T('Abbrechen')], defaultId: 0, cancelId: 1,
  });
  if (r.response === 0) await useFolder(dir);
}

/** New main folder: it starts with an empty store (collections of the old one would stay). */
async function useFolder(dir) {
  if (dir === readConfig().library) return;
  await stopSync();
  writeConfig(dir);
  fs.rmSync(STORAGE, { recursive: true, force: true });
  fs.mkdirSync(STORAGE, { recursive: true });
  setTitle(`${NAME} – ${T('lese ein …')}`);
  win?.loadURL(viewerUrl());
  startSync(true);
}

function menu() {
  const template = [
    ...(process.platform === 'darwin' ? [{ role: 'appMenu', label: NAME }] : []),
    {
      label: T('Datei'),
      submenu: [
        { label: T('Hauptordner wählen …'), accelerator: 'CmdOrCtrl+O', click: () => chooseFolder() },
        { label: T(WIN ? 'Hauptordner im Explorer zeigen' : 'Hauptordner im Finder zeigen'), click: () => { const l = readConfig().library; if (l) shell.openPath(l); } },
        { label: T('Jetzt neu einlesen'), click: async () => { await stopSync(); startSync(false); } },
        { label: T('Texturen aus Archicad übernehmen'), click: () => importTextures(true) },
        { label: T('LP_XMLConverter wählen …'), click: () => chooseConverter() },
        { type: 'separator' },
        { label: T('Viewer'), accelerator: 'CmdOrCtrl+1', click: () => win?.loadURL(viewerUrl()) },
        { label: T('Sammlungen verwalten'), accelerator: 'CmdOrCtrl+2', click: () => win?.loadURL(viewerUrl('admin.html')) },
        { type: 'separator' },
        WIN ? { role: 'quit', label: T('Beenden') } : { role: 'close', label: T('Fenster schließen') },
      ],
    },
    {
      label: T('Ansicht'),
      submenu: [
        { label: T('Neu laden'), accelerator: 'CmdOrCtrl+R', click: () => { setTitle(NAME); win?.reload(); } },
        { type: 'separator' },
        { role: 'resetZoom', label: T('Originalgröße') },
        { role: 'zoomIn', label: T('Vergrößern') },
        { role: 'zoomOut', label: T('Verkleinern') },
        { type: 'separator' },
        { role: 'togglefullscreen', label: T('Vollbild') },
        { type: 'separator' },
        {
          label: T('Sprache / Language'),
          submenu: [['de', 'Deutsch'], ['en', 'English']].map(([l, label]) => ({
            label, type: 'radio', checked: LANG === l,
            click: () => { if (LANG !== l) { setLanguage(l); win?.loadURL(win.webContents.getURL().includes('admin.html') ? viewerUrl('admin.html') : viewerUrl()); } },
          })),
        },
        ...(app.isPackaged ? [] : [{ role: 'toggleDevTools', label: T('Entwicklerwerkzeuge') }]),
      ],
    },
    {
      label: T('Hilfe'),
      submenu: [
        { label: T('Anwenderhandbuch'), click: () => openWindow(`${base}/handbuch/${LANG === 'en' ? 'GDL-Web-Viewer_User_Manual_EN.pdf' : 'GDL-Web-Viewer_Anwender_Handbuch_DE.pdf'}`) },
        {
          label: T('Lizenzen'),
          submenu: [
            { label: T('Graphisoft Public Permissions (PDF)'), click: () => openLegal('GRAPHISOFT-PUBLIC-PERMISSIONS.pdf') },
            { label: T('Hinweise und Fremdkomponenten (NOTICE.md)'), click: () => openLegal('NOTICE.md') },
            { label: T('Lizenz GNU AGPL-3.0 (LICENSE)'), click: () => openLegal('LICENSE') },
          ],
        },
        { label: T('Datenordner der App zeigen'), click: () => shell.openPath(DATA) },
        ...(WIN ? [{ type: 'separator' }, { role: 'about', label: T('Über {name}', { name: NAME }) }] : []),
      ],
    },
  ];
  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

/** A licence file of the app in an own window: the PDF with Chromium's PDF viewer, the text files as plain text. */
function openLegal(name) {
  const file = path.join(LEGAL, name);
  if (!fs.existsSync(file)) {
    dialog.showErrorBox(NAME, T('Datei fehlt: {path}', { path: file }));
    return;
  }
  if (name.endsWith('.pdf')) {
    openWindow(require('node:url').pathToFileURL(file).href);
    return;
  }
  // LICENSE has no file extension: the system may know no program for it, so the window shows the text itself
  const text = fs.readFileSync(file, 'utf8');
  openWindow(`data:text/plain;charset=utf-8,${encodeURIComponent(text)}`);
}

/** PDFs (manual) in an own window with Chromium's PDF viewer. */
function openWindow(url) {
  const w = new BrowserWindow({ width: 900, height: 1000, title: NAME, webPreferences: { plugins: true, sandbox: true, contextIsolation: true } });
  w.loadURL(url);
}

async function createWindow() {
  win = new BrowserWindow({
    width: 1400, height: 900, minWidth: 800, minHeight: 560,
    title: NAME,
    backgroundColor: '#f3f4f6',
    // preload: only "choose the main folder" for the folder button of the viewer
    webPreferences: { sandbox: true, contextIsolation: true, nodeIntegration: false, preload: path.join(__dirname, 'preload.js') },
  });
  // the window title belongs to the app (name, progress), not to the page
  win.on('page-title-updated', e => { e.preventDefault(); win.setTitle(title); });
  win.webContents.setWindowOpenHandler(({ url }) => {
    if (url.startsWith(base) && /\.(pdf|txt)($|\?)/i.test(url)) {
      openWindow(url);
    } else if (/^https?:\/\//.test(url) && !url.startsWith(base)) {
      shell.openExternal(url);
    } else if (url.startsWith(base)) {
      win.loadURL(url);
    }
    return { action: 'deny' };
  });
  // only the local server inside the window
  win.webContents.on('will-navigate', (e, url) => {
    if (!url.startsWith(base)) {
      e.preventDefault();
      if (/^https?:\/\//.test(url)) shell.openExternal(url);
    }
  });
  win.on('closed', () => { win = null; });
  await win.loadURL(viewerUrl());
}

app.setName(NAME);
function aboutPanel() {
  app.setAboutPanelOptions({
    applicationName: NAME,
    applicationVersion: app.getVersion(),
    version: '',
    copyright: `© ${new Date().getFullYear()} Joachim Sühlo\n${T('Lizenz: GNU AGPL-3.0 – freie Software, Quelltext offen')}`,
    credits: T('Enthält PHP 8.4 (PHP License 3.01), Electron und Chromium. Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product. Einzelheiten: Hilfe → Lizenzen (GRAPHISOFT-PUBLIC-PERMISSIONS.pdf, NOTICE.md, LICENSE).'),
    website: 'https://gdlviewer.com',
  });
}
const changedNote = () => title.includes(' · ') && (title.includes('Neu laden') || title.includes('Reload'));

app.on('before-quit', () => {
  app.isQuitting = true;
  clearTimeout(rescan);
  sync?.kill();
  server?.kill();
});
app.on('window-all-closed', () => app.quit());
// the folder button of the viewer (preload.js); only from the page of the local server
ipcMain.handle('gdl:choose-folder', e => (e.senderFrame?.url ?? '').startsWith(base) ? chooseFolder() : undefined);
// a folder dragged onto the viewer page (path from preload.js)
ipcMain.handle('gdl:drop-folder', (e, dir) => (e.senderFrame?.url ?? '').startsWith(base) ? dropFolder(dir) : undefined);
// language chosen in the viewer's settings: menus and dialogs follow (the page reloads itself)
ipcMain.handle('gdl:set-language', (e, l) => { if ((e.senderFrame?.url ?? '').startsWith(base)) setLanguage(l); });
// LP_XMLConverter in the viewer's settings: which one is used, choose another one, back to the one of Archicad
ipcMain.handle('gdl:converter', e => (e.senderFrame?.url ?? '').startsWith(base) ? converterState() : null);
ipcMain.handle('gdl:choose-converter', e => (e.senderFrame?.url ?? '').startsWith(base) ? chooseConverter() : undefined);
ipcMain.handle('gdl:reset-converter', e => (e.senderFrame?.url ?? '').startsWith(base) ? resetConverter() : undefined);

app.whenReady().then(async () => {
  try {
    let saved = null;
    try { saved = JSON.parse(fs.readFileSync(UI, 'utf8')).lang; } catch { /* first start */ }
    LANG = saved === 'de' || saved === 'en' ? saved : app.getLocale().toLowerCase().startsWith('de') ? 'de' : 'en';
    aboutPanel();
    menu();
    await startServer();
    await createWindow();
    importTextures();
    const library = readConfig().library;
    if (!library || !fs.existsSync(library)) {
      await chooseFolder(true);
    } else {
      // keep the settings up to date with this version of the app, the store stays
      writeConfig(library);
      startSync(!fs.existsSync(path.join(STORAGE, 'objects')) || fs.readdirSync(path.join(STORAGE, 'objects')).length === 0);
    }
  } catch (e) {
    dialog.showErrorBox(NAME, String(e?.message ?? e));
    app.quit();
  }
});
