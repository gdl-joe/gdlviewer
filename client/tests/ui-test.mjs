// Automatic test of the viewer interface in a real browser (puppeteer-core, the browser installed on this
// machine). Runs against a running server — by default the local Herd site.
//
//   npm run test:ui                         (in client/, after npm run build)
//   GDLWEB_URL=http://localhost:5173 npm run test:ui
//   GDLWEB_BROWSER="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" npm run test:ui
//
// Screenshots of every size and of failures: tests/ui-out/ (not in Git). Exit code 1 when a check fails.
// Under the Claude sandbox the browser cannot start (run it outside).

import { existsSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';

const BASE = (process.env.GDLWEB_URL ?? 'http://GDL_Web_Viewer.test').replace(/\/$/, '');
// a stair object with handrail profiles, dialog pages and hotspots from your own library
const STAIR = process.env.GDLWEB_UI_STAIR ?? 'pilot-stair';
const OUT = join(dirname(fileURLToPath(import.meta.url)), 'ui-out');
const BROWSERS = [
  process.env.GDLWEB_BROWSER,
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
  '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
  '/Applications/Chromium.app/Contents/MacOS/Chromium',
].filter(Boolean);
const executablePath = BROWSERS.find(p => existsSync(p));
if (!executablePath) {
  console.error('Kein Browser gefunden – Pfad über GDLWEB_BROWSER angeben.');
  process.exit(2);
}
mkdirSync(OUT, { recursive: true });

const wait = ms => new Promise(r => setTimeout(r, ms));
const results = [];
const browser = await puppeteer.launch({ executablePath, headless: 'new', args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader'] });

/** A fresh page; JavaScript errors of the page fail the running check. */
async function page(viewport = { width: 1440, height: 900 }) {
  const p = await browser.newPage();
  await p.setViewport(viewport);
  p.errors = [];
  p.on('pageerror', e => p.errors.push(e.message));
  return p;
}

/**
 * Open the viewer and wait until the model is there: the status line names the bodies or the elements;
 * embedded (kompakt, plain) the status line stays empty on purpose — there the loading indicator counts.
 */
async function open(p, query) {
  await p.goto(`${BASE}/?${query}`, { waitUntil: 'networkidle0' });
  if (/(^|&)embed=1/.test(query)) {
    await p.waitForFunction(() => document.querySelector('#busy')?.hidden !== false && document.querySelector('#viewport canvas'), { timeout: 20000 });
    await wait(1500);
    return;
  }
  await p.waitForFunction(() => /Körper|Elemente/.test(document.querySelector('#status')?.textContent ?? ''), { timeout: 20000 });
}

async function check(name, p, fn) {
  try {
    await fn();
    if (p.errors.length) throw new Error('Fehler der Seite: ' + p.errors.join(' | '));
    results.push([name, true, '']);
  } catch (e) {
    results.push([name, false, String(e.message ?? e).split('\n')[0]]);
    await p.screenshot({ path: join(OUT, `FEHLER-${name.replace(/[^\wäöüÄÖÜß-]+/g, '_')}.png`) }).catch(() => {});
  }
}

const assert = (ok, msg) => { if (!ok) throw new Error(msg); };
const visible = (p, sel) => p.$eval(sel, e => { const r = e.getBoundingClientRect(); return !e.closest('[hidden]') && r.width > 0 && r.height > 0; }).catch(() => false);
const parSearch = (p, q) => p.evaluate(q => { const i = document.querySelector('.par-search input'); i.value = q; i.dispatchEvent(new Event('input')); }, q);

// ---------------------------------------------------------------- desktop
{
  const p = await page();
  await check('Laden', p, async () => {
    await open(p, `gsm=${STAIR}&panel=1&theme=light`);
    assert(await visible(p, '#viewport canvas'), '3D-Ansicht fehlt');
  });

  await check('Objektwahl mit Suche', p, async () => {
    const before = await p.$eval('.obj-button .name', e => e.textContent);
    await p.click('.obj-button');
    await p.type('.obj-pop input', 'tür');
    const rows = await p.$$eval('.obj-row', rs => rs.map(r => r.textContent));
    assert(rows.length > 0, 'Suche „tür“ findet nichts');
    await p.keyboard.press('Enter');
    await p.waitForFunction(b => document.querySelector('.obj-button .name')?.textContent !== b, { timeout: 15000 }, before);
    await p.waitForFunction(() => /Körper/.test(document.querySelector('#status')?.textContent ?? ''), { timeout: 20000 });
  });

  await check('Parameter ändern und rückgängig', p, async () => {
    await open(p, `gsm=${STAIR}&panel=1&theme=light`);
    await p.click('.rail-item[data-tab="par"]');
    await parSearch(p, 'int_profil_handlauf');
    const sel = '#tab-par .par-row:not([hidden]) select';
    assert(await p.$eval(sel, s => s.value) === '1', 'Vorgabe ist nicht 1');
    await p.select(sel, '2');
    await p.waitForFunction(() => !document.querySelector('#undo')?.disabled, { timeout: 15000 });
    await p.click('#undo');
    await p.waitForFunction(s => document.querySelector(s)?.value === '1', { timeout: 15000 }, sel);
  });

  await check('Profilauswahl mit Vorschaubild', p, async () => {
    await parSearch(p, 'int_profil_handlauf');
    await p.select('#tab-par .par-row:not([hidden]) select', '3');
    await wait(4000);
    await parSearch(p, 'myProfileIdx');
    await p.click('#tab-par .par-row:not([hidden]) .pk-button');
    const rows = await p.$$eval('.pk-popup .pk-row', rs => rs.map(r => Boolean(r.querySelector('.pk-prev.square svg path'))));
    assert(rows.length >= 50, `nur ${rows.length} Profile in der Liste`);
    assert(rows.every(Boolean), 'Profil ohne Vorschaubild');
    await p.keyboard.press('Escape');
  });

  await check('Grundriss', p, async () => {
    await p.click('[data-view="2d"]');
    await wait(1500);
    assert(await p.$$eval('.plan-svg polyline, .plan-svg polygon, .plan-svg path', e => e.length) > 0, 'Grundriss leer');
    await p.click('[data-view="3d"]');
  });

  await check('Hell/Dunkel', p, async () => {
    const t0 = await p.evaluate(() => document.documentElement.dataset.theme);
    await p.click('#theme-btn');
    assert(await p.evaluate(() => document.documentElement.dataset.theme) !== t0, 'Thema wechselt nicht');
  });
  await p.screenshot({ path: join(OUT, 'desktop.png') });
  await p.close();
}

{
  const p = await page();
  await check('Klick zur Quelle im Grundriss', p, async () => {
    await open(p, 'lib=selfgdl&gsm=selfgdl_ARMC&start=2d&theme=light');
    const pt = await p.evaluate(() => {
      const el = [...document.querySelectorAll('.plan-svg [data-src]')].find(e => e.getTotalLength);
      if (!el) return null;
      const q = el.getPointAtLength(el.getTotalLength() / 2);
      const s = new DOMPoint(q.x, q.y).matrixTransform(el.getScreenCTM());
      return { x: s.x, y: s.y };
    });
    assert(pt, 'kein Element mit Quelle');
    await p.mouse.click(pt.x, pt.y);
    await wait(300);
    assert(/Zeile \d+/.test(await p.$eval('#status', e => e.textContent)), 'Statuszeile nennt keine Zeile');
  });
  await p.close();
}

// ---------------------------------------------------------------- variants (iframe flag)
{
  const p = await page({ width: 900, height: 640 });
  await check('Variante schlicht (selfGDL)', p, async () => {
    await open(p, 'embed=1&ui=schlicht&lib=selfgdl&gsm=selfgdl_BLOCK&start=auto&theme=light');
    assert(await p.evaluate(() => document.body.classList.contains('ui-schlicht')), 'Klasse ui-schlicht fehlt');
    assert(await p.evaluate(() => document.body.classList.contains('panel-closed')), 'Panel ist offen');
    assert(await visible(p, '#settings-toggle'), 'Knopf „Einstellungen“ fehlt');
    assert(!(await visible(p, '#rail-ver')), 'Verlauf sichtbar');
    await p.click('#settings-toggle');
    assert(!(await p.evaluate(() => document.body.classList.contains('panel-closed'))), 'Einstellungen öffnen nicht');
    await p.screenshot({ path: join(OUT, 'schlicht.png') });
  });
  await check('Variante kompakt', p, async () => {
    await open(p, `embed=1&gsm=${STAIR}&theme=light`);
    assert(await p.evaluate(() => document.body.classList.contains('ui-kompakt')), 'Klasse ui-kompakt fehlt');
    assert(!(await visible(p, '#theme-btn')), 'Themenknopf sichtbar');
    await p.screenshot({ path: join(OUT, 'kompakt.png') });
  });
  await p.close();
}

// ---------------------------------------------------------------- stacked layout (VS Code)
{
  const p = await page({ width: 720, height: 1100 });
  await p.evaluateOnNewDocument(() => { try { localStorage.removeItem('gdlweb.stack'); } catch { /* blocked */ } });
  await check('Stapel: Dialog, 3D, Grundriss', p, async () => {
    await open(p, `gsm=${STAIR}&layout=stapel&theme=light`);
    const h = sel => p.$eval(sel, e => (e.hidden || e.closest('[hidden]') ? 0 : Math.round(e.getBoundingClientRect().height)));
    assert(await h('#panel') > 0 && await h('#view3d') > 0 && await h('#planport') > 0, 'nicht alle drei sichtbar');
    await p.click('[data-view="3d"]');
    await wait(800);
    assert(await h('#view3d') === 0 && await h('#planport') > 0, '3D lässt sich nicht abschalten');
    await p.click('[data-view="2d"]');
    await wait(800);
    assert(await p.evaluate(() => document.body.classList.contains('dialog-only')), 'nur Dialog fehlt');
    assert(await visible(p, '[data-view="3d"]'), 'Schalter bei „nur Dialog“ nicht erreichbar');
    await p.click('[data-view="ui"]');
    assert(await p.evaluate(() => document.body.classList.contains('dialog-only')), 'letzter Bereich ließ sich abschalten');
    await p.screenshot({ path: join(OUT, 'stapel.png') });
  });
  await p.close();
}

// ---------------------------------------------------------------- tablet and phone (touch)
for (const [name, vp] of [
  ['Tablet quer', { width: 1024, height: 768, hasTouch: true, isMobile: true }],
  ['Tablet hoch', { width: 768, height: 1024, hasTouch: true, isMobile: true }],
  ['Handy', { width: 390, height: 844, hasTouch: true, isMobile: true, deviceScaleFactor: 2 }],
]) {
  const p = await page(vp);
  await check(name, p, async () => {
    await open(p, `gsm=${STAIR}&theme=light`);
    const overflow = await p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assert(overflow <= 1, `waagerechter Überlauf ${overflow} px`);
    const bar = await p.$eval('[data-view="3d"]', e => e.closest('div')?.getBoundingClientRect().right ?? 0);
    assert(bar <= vp.width + 1, 'Werkzeugleiste ragt aus dem Bild');
    if (vp.width <= 820) {
      assert(await p.evaluate(() => document.body.classList.contains('panel-closed')), 'Panel startet offen');
      // the panel button of the toolbar is hidden on phones: the rail opens the panel there
      await p.tap((await visible(p, '#panel-open')) ? '#panel-open' : '.rail-item[data-tab="ui"]');
      await wait(400);
      assert(await visible(p, '#panel'), 'Panel öffnet nicht');
      const panelRight = await p.$eval('#panel', e => e.getBoundingClientRect().right);
      assert(panelRight <= vp.width + 1, 'Panel ragt aus dem Bild');
    }
    await p.screenshot({ path: join(OUT, `${name.replace(/ /g, '-')}.png`) });
  });
  await p.close();
}

await browser.close();

const failed = results.filter(r => !r[1]);
for (const [name, ok, msg] of results) console.log(`${ok ? '✓' : '✗'} ${name}${msg ? ' — ' + msg : ''}`);
console.log(`\n${results.length - failed.length} von ${results.length} bestanden · Bilder: ${OUT}`);
process.exit(failed.length ? 1 : 0);
