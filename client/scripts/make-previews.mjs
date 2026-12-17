// Preview pictures for the object choice: every placeable object without its own preview (embedded picture 0)
// is opened once in the viewer (?preview=1, default values) and pictured on white — 3D without grid, objects
// without bodies as floor plan. Stored as server/storage/objects/<id>/images/preview.png; an embedded preview
// always wins (ObjectStore::previewImage).
//
//   node scripts/make-previews.mjs            only objects without a picture
//   node scripts/make-previews.mjs --alle     make every picture again (after changed objects)
//   GDLWEB_URL=http://localhost:8080 …        another local server (default: the Herd site)
//
// Runs against a running local server with the built interface; the browser as in tests/ui-test.mjs.
// Under the Claude sandbox the browser cannot start (run it outside).

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';

const BASE = (process.env.GDLWEB_URL ?? 'http://GDL_Web_Viewer.test').replace(/\/$/, '');
const STORE = join(dirname(fileURLToPath(import.meta.url)), '../../server/storage/objects');
const SIZE = 320; // px; the choice shows 40 px (80 px on sharp screens)
const all = process.argv.includes('--alle');
const executablePath = [
  process.env.GDLWEB_BROWSER,
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
  '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
].filter(Boolean).find(p => existsSync(p));
if (!executablePath) {
  console.error('Kein Browser gefunden – Pfad über GDLWEB_BROWSER angeben.');
  process.exit(2);
}

/** The object brings its own preview (embedded picture 0 in images.json). */
function hasOwnPreview(id) {
  try {
    const map = JSON.parse(readFileSync(join(STORE, id, 'images', 'images.json'), 'utf8'));
    return Array.isArray(map) ? map.length > 0 && map[0] != null : map['0'] != null;
  } catch {
    return false;
  }
}

const list = await (await fetch(`${BASE}/api.php?action=objects`)).json();
const todo = (list.objects ?? []).filter(o => /^[a-z0-9][a-z0-9-]{0,127}$/.test(o.id) && existsSync(join(STORE, o.id))
  && !hasOwnPreview(o.id) && (all || !existsSync(join(STORE, o.id, 'images', 'preview.png'))));
console.log(`${todo.length} Objekte ohne Vorschaubild${all ? ' (--alle)' : ''}`);

const browser = await puppeteer.launch({ executablePath, headless: 'new', args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader'] });
const page = await browser.newPage();
await page.setViewport({ width: SIZE, height: SIZE });
let made = 0;
const failed = [];
for (const o of todo) {
  try {
    await page.goto(`${BASE}/?id=${encodeURIComponent(o.id)}&preview=1&ui=schlicht&theme=light&panel=0`, { waitUntil: 'networkidle0' });
    // calculated: the status names bodies or elements, or an error
    await page.waitForFunction(() => {
      const s = document.querySelector('#status');
      return typeof window.gdlPreview === 'function' && document.querySelector('#busy')?.hidden !== false
        && (/Körper|Elemente/.test(s?.textContent ?? '') || s?.classList.contains('error'));
    }, { timeout: 30000 });
    const error = await page.$eval('#status', s => (s.classList.contains('error') ? s.textContent : ''));
    if (error) throw new Error(error.slice(0, 120));
    await new Promise(r => setTimeout(r, 600)); // last frame (fit, shadows)
    const url = await page.evaluate(() => window.gdlPreview());
    const dir = join(STORE, o.id, 'images');
    mkdirSync(dir, { recursive: true });
    writeFileSync(join(dir, 'preview.png'), Buffer.from(url.split(',')[1], 'base64'));
    made++;
    process.stdout.write(`  ✓ ${o.libraryTitle ?? ''} · ${o.name}\n`);
  } catch (e) {
    failed.push(`${o.id}: ${e.message}`);
    process.stdout.write(`  ✗ ${o.libraryTitle ?? ''} · ${o.name}\n`);
  }
}
await browser.close();
console.log(`${made} Vorschaubilder erzeugt${failed.length ? `, ${failed.length} nicht:\n  ${failed.join('\n  ')}` : ''}`);
process.exit(failed.length ? 1 : 0);
