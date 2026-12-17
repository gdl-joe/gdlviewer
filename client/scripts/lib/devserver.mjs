// Shared by gdl-probe.mjs and gdl-images.mjs: a live-preview server of its own for one GDL object (free port, stopped
// with the process), and the browser for pictures.

import { spawn } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
export const SERVER = resolve(HERE, '../../../server');
export const DIST = resolve(HERE, '../../dist/index.html');
export const SCRIPT_FILES = { master: '1-Master-Script.gdl', parameter: '2-Parameter-Script.gdl', '2d': '3-2D-Script.gdl', '3d': '4-3D-Script.gdl',
  ui: '5-Interface-Script.gdl', properties: '6-Properties-Script.gdl', forward: '7-Forward-Script.gdl', backward: '8-Backward-Script.gdl' };

export function fail(msg) {
  console.error(msg);
  process.exit(1);
}

/**
 * Where the object lives for the live preview: a folder in <project>/02_source stays there (CALL finds the project's
 * macros); any other folder, or loose script files, become a temporary project.
 *
 * @param {{folder?: string|null, scripts?: Record<string, string>, params?: string[]}} what
 * @returns {{root: string, src: string, temp: string|null}}
 */
export function locate({ folder = null, scripts = {}, params = [] }) {
  if (folder) {
    if (!existsSync(join(folder, 'Parameters.xml'))) fail(`Kein Quellordner (Parameters.xml fehlt): ${folder}`);
    const at = folder.lastIndexOf('/02_source/');
    if (at > 0) return { root: dirname(folder.slice(0, at)), src: folder, temp: null };
    const temp = mkdtempSync(join(tmpdir(), 'gdl-probe-'));
    const src = join(temp, 'Probe.project/02_source', basename(folder));
    cpSync(folder, src, { recursive: true });
    return { root: temp, src, temp };
  }
  const temp = mkdtempSync(join(tmpdir(), 'gdl-probe-'));
  const src = join(temp, 'Probe.project/02_source/Probe');
  mkdirSync(src, { recursive: true });
  for (const [type, file] of Object.entries(SCRIPT_FILES)) {
    writeFileSync(join(src, file), scripts[type] ? readFileSync(scripts[type], 'utf8') : '');
  }
  const xmlEscape = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;');
  const list = [['Length', 'A', 1], ['Length', 'B', 1], ['Length', 'ZZYZX', 1],
    ...params.map(p => { const [t, n, ...v] = p.split(':'); return [t, n, v.join(':')]; })];
  const value = (t, v) => (t === 'String' ? `<![CDATA["${v}"]]>` : xmlEscape(v === '' ? 0 : v));
  writeFileSync(join(src, 'Parameters.xml'), '<ParamSection><Parameters>'
    + list.map(([t, n, v]) => `<${t} Name="${n}"><Description><![CDATA["${n}"]]></Description><Value>${value(t, v)}</Value></${t}>`).join('')
    + '</Parameters></ParamSection>');
  return { root: temp, src, temp };
}

/**
 * Start the live-preview server (bin/dev-router.php) for $root; it stops when the process ends.
 *
 * @returns {Promise<{base: string, stop: () => void}>}
 */
export async function startServer(root, temp = null) {
  if (!existsSync(DIST)) fail('Die Oberfläche ist nicht gebaut: im Ordner client „npm run build“ ausführen.');
  const port = await new Promise(res => { const s = createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); });
  const base = `http://127.0.0.1:${port}`;
  const php = spawn('php', ['-S', `127.0.0.1:${port}`, join(SERVER, 'bin/dev-router.php')], {
    env: { ...process.env, GDLWEB_DEV_ROOT: root }, stdio: 'ignore',
  });
  php.unref(); // the server alone does not keep node running
  const stop = () => {
    php.kill();
    if (temp) rmSync(temp, { recursive: true, force: true });
  };
  process.on('exit', stop);
  for (let i = 0; ; i++) {
    try {
      if ((await fetch(`${base}/api.php?action=health`)).ok) break;
    } catch { /* not up yet */ }
    if (i > 50) fail('Der PHP-Server startet nicht (php im PATH? Port frei?)');
    await new Promise(r => setTimeout(r, 100));
  }
  return { base, stop };
}

/** A Chromium browser as for tests/ui-test.mjs, or null. */
export async function launchBrowser() {
  const executablePath = [process.env.GDLWEB_BROWSER, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge', '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
    '/Applications/Chromium.app/Contents/MacOS/Chromium'].filter(Boolean).find(p => existsSync(p));
  if (!executablePath) return null;
  const { default: puppeteer } = await import('puppeteer-core');
  return puppeteer.launch({ executablePath, headless: 'new', args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader'] });
}

/** Wait until the viewer has calculated (status names bodies or elements, or an error). */
export async function waitCalculated(page) {
  await page.waitForFunction(() => {
    const s = document.querySelector('#status');
    return typeof window.gdlPreview === 'function' && document.querySelector('#busy')?.hidden !== false
      && (/Körper|Elemente/.test(s?.textContent ?? '') || s?.classList.contains('error'));
  }, { timeout: 60000 });
  await new Promise(r => setTimeout(r, 600));
}

/** Values as ?cfg= (base64url JSON, like the viewer's configuration link). */
export const cfgParam = values => (Object.keys(values).length ? '&cfg=' + Buffer.from(JSON.stringify(values)).toString('base64url') : '');
