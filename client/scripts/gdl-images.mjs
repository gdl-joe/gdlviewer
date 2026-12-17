// Bilder für Handbücher: rechnet ein GDL-Objekt wie der Viewer und legt je Variante (Satz Parameterwerte)
// 3D, Grundriss und die Seiten des Einstellungsdialogs als PNG ab — auf Weiß, ohne Fensterrahmen, auf den Inhalt
// beschnitten.
//
//   node scripts/gdl-images.mjs <Objektordner> [--varianten <datei.json>] [--set name=wert …] [--out <Ordner>]
//                               [--faktor 2] [--nur 3d,grundriss,dialog]
//
// Objektordner: Quellordner mit 1-Master-Script.gdl … und Parameters.xml (wie gdl-probe.mjs; in <Projekt>/02_source/
// findet CALL die Makros des Projekts). Ohne --varianten: eine Variante „standard“ mit den Werten aus --set.
//
// Variantendatei:
//   { "varianten": [
//       { "name": "gerade",  "werte": { "int_anz_stg": 12 } },
//       { "name": "gewendelt", "werte": { … }, "bilder": ["3d", "grundriss"] },
//       { "name": "dialog", "bilder": ["dialog"], "seiten": [1, 3] } ] }
// bilder: Vorgabe alle drei; seiten: Dialogseiten (Vorgabe alle).
//
// Ausgabe: <out>/<objekt>-<variante>-3d.png, -grundriss.png, -dialog-<seite>.png (Vorgabe für <out>:
// ./gdl-bilder/<Objekt>). Fehler und Warnungen je Variante stehen unter „Hinweise“; Exit-Code 2 bei einem Fehler oder
// einem fehlenden Bild, 1 bei einem Fehler des Werkzeugs. --faktor: Pixel je Bildschirmpunkt (2 = scharf im Druck). Braucht PHP 8.3, die gebaute
// Oberfläche (npm run build) und einen Chromium-Browser; unter der Claude-Sandbox ohne Sandbox starten.

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';
import { cfgParam, fail, launchBrowser, locate, startServer, waitCalculated } from './lib/devserver.mjs';

const KINDS = ['3d', 'grundriss', 'dialog'];

// ---- arguments
const argv = process.argv.slice(2);
const opts = { folder: null, variants: null, set: {}, out: null, factor: 2, only: KINDS };
for (let i = 0; i < argv.length; i++) {
  const a = argv[i];
  const next = () => argv[++i] ?? fail(`${a}: Wert fehlt`);
  if (a === '--varianten') opts.variants = resolve(next());
  else if (a === '--set') {
    const [k, ...v] = next().split('=');
    const raw = v.join('=');
    opts.set[k] = raw !== '' && !Number.isNaN(Number(raw.replace(',', '.'))) ? Number(raw.replace(',', '.')) : raw;
  } else if (a === '--out') opts.out = resolve(next());
  else if (a === '--faktor') opts.factor = Number(next()) || fail('--faktor: Zahl erwartet');
  else if (a === '--nur') opts.only = next().split(',').map(s => s.trim());
  else if (a.startsWith('--')) fail(`Unbekannte Option ${a}`);
  else opts.folder = resolve(a);
}
if (!opts.folder) {
  fail('Aufruf: node scripts/gdl-images.mjs <Objektordner> [--varianten <datei.json>] [--set name=wert …] [--out <Ordner>] [--faktor 2] [--nur 3d,grundriss,dialog]');
}
for (const k of opts.only) if (!KINDS.includes(k)) fail(`--nur: ${k} unbekannt (${KINDS.join(', ')})`);

let variants;
if (opts.variants) {
  let data;
  try {
    data = JSON.parse(readFileSync(opts.variants, 'utf8'));
  } catch (e) {
    fail(`Variantendatei nicht lesbar: ${e.message}`);
  }
  variants = Array.isArray(data?.varianten) ? data.varianten : fail('Variantendatei: Liste „varianten“ fehlt');
  variants.forEach((v, i) => {
    if (!/^[\p{L}\p{N}_-]+$/u.test(v?.name ?? '')) fail(`Variante ${i + 1}: „name“ fehlt oder enthält Leer-/Sonderzeichen`);
    for (const k of v.bilder ?? []) if (!KINDS.includes(k)) fail(`Variante ${v.name}: Bild „${k}“ unbekannt (${KINDS.join(', ')})`);
  });
} else {
  variants = [{ name: 'standard', werte: opts.set }];
}

// ---- server and browser
const { root, src, temp } = locate({ folder: opts.folder });
const { base } = await startServer(root, temp);
const name = basename(src);
const out = opts.out ?? resolve('gdl-bilder', name);
mkdirSync(out, { recursive: true });
const browser = await launchBrowser();
if (!browser) fail('Kein Browser gefunden (GDLWEB_BROWSER).');

/** Cut a picture to its non-white content plus a margin (in the browser: no image library needed here). */
const trim = (page, url, pad) => page.evaluate(async (url, pad) => {
  const img = new Image();
  img.src = url;
  await img.decode();
  const c = document.createElement('canvas');
  c.width = img.width;
  c.height = img.height;
  const g = c.getContext('2d');
  g.drawImage(img, 0, 0);
  const px = g.getImageData(0, 0, c.width, c.height).data;
  let x0 = c.width, y0 = c.height, x1 = -1, y1 = -1;
  for (let y = 0; y < c.height; y++) {
    for (let x = 0; x < c.width; x++) {
      const i = (y * c.width + x) * 4;
      // not white and not transparent
      if (px[i + 3] > 8 && (px[i] < 250 || px[i + 1] < 250 || px[i + 2] < 250)) {
        if (x < x0) x0 = x;
        if (x > x1) x1 = x;
        if (y < y0) y0 = y;
        if (y > y1) y1 = y;
      }
    }
  }
  if (x1 < 0) return null; // empty
  x0 = Math.max(0, x0 - pad); y0 = Math.max(0, y0 - pad);
  x1 = Math.min(c.width - 1, x1 + pad); y1 = Math.min(c.height - 1, y1 + pad);
  const o = document.createElement('canvas');
  o.width = x1 - x0 + 1;
  o.height = y1 - y0 + 1;
  const og = o.getContext('2d');
  og.fillStyle = '#fff';
  og.fillRect(0, 0, o.width, o.height);
  og.drawImage(c, -x0, -y0);
  return o.toDataURL('image/png');
}, url, pad);

const save = (file, url) => {
  writeFileSync(join(out, file), Buffer.from(url.split(',')[1], 'base64'));
  return join(out, file);
};

// ---- every variant: one page load, then 3D, floor plan, dialog pages
const made = [];
const problems = [];
let hard = false; // an error or a missing picture (warnings alone: exit 0)
try {
  const page = await browser.newPage();
  // wide enough that the panel never scales a dialog down (fitPanel: up to width − 484 px)
  await page.setViewport({ width: 1600, height: 1000, deviceScaleFactor: opts.factor });
  for (const v of variants) {
    const want = (v.bilder ?? KINDS).filter(k => opts.only.includes(k));
    const prefix = `${name}-${v.name}`;
    await page.goto(`${base}/?src=${encodeURIComponent(src)}&preview=1&ui=voll&theme=light&panel=0${cfgParam(v.werte ?? {})}`,
      { waitUntil: 'networkidle0' });
    await waitCalculated(page);
    // errors and warnings: a picture of a half-built object must not go into a handbook unnoticed
    const info = await page.evaluate(() => window.gdlInfo());
    const seen = new Set();
    for (const h of info.problems) {
      const line = `${v.name}: ${h.sev} [${h.script ?? '?'} Z. ${h.line ?? '?'}] ${h.text}`;
      if (!seen.has(line)) problems.push(line);
      seen.add(line);
      if (h.sev === 'Fehler') hard = true;
    }

    if (want.includes('3d')) {
      if (info.bounds) {
        const url = await trim(page, await page.evaluate(() => window.gdlPreview('3d')), 12 * opts.factor);
        if (url) made.push(save(`${prefix}-3d.png`, url));
        else { problems.push(`${v.name}: 3D-Bild leer`); hard = true; }
      } else { problems.push(`${v.name}: keine 3D-Körper`); hard = true; }
    }
    if (want.includes('grundriss')) {
      const url = await trim(page, await page.evaluate(s => window.gdlPreview('2d', s), 1200 * opts.factor), 12 * opts.factor);
      if (url) made.push(save(`${prefix}-grundriss.png`, url));
      else { problems.push(`${v.name}: Grundriss leer`); hard = true; }
    }
    if (want.includes('dialog')) {
      const pages = await page.evaluate(() => window.gdlDialog.pages());
      if (!pages.length) { problems.push(`${v.name}: kein Einstellungsdialog`); hard = true; }
      const ids = v.seiten ?? pages.map(p => p.id);
      for (const id of ids) {
        if (!pages.some(p => p.id === id)) {
          problems.push(`${v.name}: Dialogseite ${id} gibt es nicht (${pages.map(p => p.id).join(', ')})`);
          hard = true;
          continue;
        }
        await page.evaluate(id => window.gdlDialog.show(id), id);
        await page.waitForFunction(() => document.querySelector('#busy')?.hidden !== false, { timeout: 60000 });
        await new Promise(r => setTimeout(r, 300)); // pictures of the dialog (UI_PICT)
        const box = await page.$('#dialog-host .gdl-dialog');
        if (!box) {
          problems.push(`${v.name}: Dialogseite ${id} nicht dargestellt`);
          hard = true;
          continue;
        }
        const file = join(out, `${prefix}-dialog-${id}.png`);
        await box.screenshot({ path: file });
        made.push(file);
      }
    }
  }
} finally {
  await browser.close();
}

console.log(`GDL-Bilder: ${name} — ${variants.length} Variante(n), ${made.length} Bilder in ${out}`);
for (const f of made) console.log(`  ${basename(f)}`);
if (problems.length) console.log(`Hinweise:\n  ${problems.join('\n  ')}`);
process.exit(hard ? 2 : 0);
