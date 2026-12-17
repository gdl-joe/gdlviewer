// GDL-Prüfstand: rechnet ein GDL-Objekt (oder einzelne Skripte) so wie der Viewer und berichtet, was Archicad zeigen
// würde — Fehler und Warnungen mit Skript und Zeile, PRINT, Körper, Grundriss, Dialog, Außenmaße — und legt 3D und
// Grundriss als Bild ab. Gedacht für Claude beim Schreiben von GDL: Ergebnis prüfen, bevor es in Archicad geprüft wird.
//
//   node scripts/gdl-probe.mjs <Objektordner> [--set name=wert …] [--lage umgeklappt,gespiegelt,gedreht]
//                              [--zeige name,…] [--koerper] [--out <Ordner>] [--keine-bilder] [--json]
//   node scripts/gdl-probe.mjs --3d <datei.gdl> [--2d <datei.gdl>] [--master <datei.gdl>] [--param Typ:name:wert …] …
//
// Objektordner: Quellordner mit 1-Master-Script.gdl … und Parameters.xml. Liegt er in <Projekt>/02_source/, findet
// CALL die Makros des Projekts und UI_PICT die Bilder (wie die Live-Vorschau in VS Code). Sonst wird nur der Ordner
// selbst gerechnet. --set setzt Parameterwerte (das Parameter-Skript sieht den ERSTEN Namen in GLOB_MODPAR_NAME).
//
// Arrays: --set name=<JSON>, Indizes wie in GDL ab 1. Eine Liste setzt ab Index 1, ein Objekt einzelne Indizes;
// alle übrigen Einträge kommen aus der Parameters.xml (der Server ersetzt ein Array sonst vollständig):
//   --set 'int_reihen={"2":3}'   --set 'z_feld_hoehe={"2":[0.3,0.5]}'   --set 'x_breite=[0.3,0.4]'
// --set WIDO_SILL=<m>: Anschlagtiefe direkt (Kontextvariable, auch ohne AC_wido_sill; vor AC_wido_sill) — für die
//   Außenzone der Laibung; die simulierte Wand ist Putz 1,5 | Ziegel 33,5 | Putz 1,5 cm, beide Putze als Bekleidung.
// --lage: Tür/Fenster in der Wand wie das Menü „Lage“ (WIDO_REVEAL_SIDE, SYMB_MIRRORED, SYMB_ROTANGLE 180);
//   auch englisch flipped, mirrored, rotated.
// --zeige: Werte nach dem Parameter-Skript (Zurückschreiben prüfen); bei 2D-Arrays nur die Zeilen, die von der
//   Vorgabe abweichen. --koerper: je Körper Quelle, Tiefe (Extrusion), Lage, Material und die Ausdehnung von Umriss
//   und Löchern im Körpersystem — für Maßprüfungen.
// Skriptdateien statt Objekt: ein Prüfobjekt mit A, B, ZZYZX und den Parametern aus --param (Typ wie in Parameters.xml:
// Length, RealNum, Integer, Boolean, Angle, String, Material, PenColor, FillPattern, LineType, BuildingMaterial).
//
// Ausgabe: Bericht auf der Konsole, Bilder unter <out> (Vorgabe: $TMPDIR/gdl-probe/<Objekt>/). Exit-Code 2 bei einem
// Fehler in einem Skript, 1 bei einem Fehler des Werkzeugs. Braucht PHP 8.3, die gebaute Oberfläche (npm run build) und
// für die Bilder einen Chromium-Browser (wie tests/ui-test.mjs); unter der Claude-Sandbox ohne Sandbox starten.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join, resolve } from 'node:path';
import { cfgParam, fail, launchBrowser, locate, startServer, waitCalculated } from './lib/devserver.mjs';

// ---- arguments
const argv = process.argv.slice(2);
const opts = { set: {}, params: [], scripts: {}, out: null, images: true, json: false, folder: null,
  place: {}, show: [], bodies: false };
const PLACE_KEYS = { umgeklappt: 'flipped', gespiegelt: 'mirrored', gedreht: 'rotated', flipped: 'flipped', mirrored: 'mirrored', rotated: 'rotated' };
for (let i = 0; i < argv.length; i++) {
  const a = argv[i];
  const next = () => argv[++i] ?? fail(`${a}: Wert fehlt`);
  if (a === '--set') {
    const [k, ...v] = next().split('=');
    const raw = v.join('=');
    if (/^\s*[[{]/.test(raw)) {
      try {
        opts.set[k] = JSON.parse(raw);
      } catch (e) {
        fail(`--set ${k}: kein gültiges JSON (${e.message})`);
      }
    } else {
      opts.set[k] = raw !== '' && !Number.isNaN(Number(raw.replace(',', '.'))) ? Number(raw.replace(',', '.')) : raw;
    }
  } else if (a === '--lage') {
    for (const w of next().split(',').map(s => s.trim().toLowerCase()).filter(Boolean)) {
      if (!PLACE_KEYS[w]) fail(`--lage: unbekannt „${w}“ (umgeklappt, gespiegelt, gedreht)`);
      opts.place[PLACE_KEYS[w]] = true;
    }
  } else if (a === '--zeige') opts.show.push(...next().split(',').map(s => s.trim()).filter(Boolean));
  else if (a === '--koerper') opts.bodies = true;
  else if (a === '--param') opts.params.push(next());
  else if (['--master', '--2d', '--3d', '--ui', '--parameter'].includes(a)) opts.scripts[a.slice(2)] = resolve(next());
  else if (a === '--out') opts.out = resolve(next());
  else if (a === '--keine-bilder') opts.images = false;
  else if (a === '--json') opts.json = true;
  else if (a.startsWith('--')) fail(`Unbekannte Option ${a}`);
  else opts.folder = resolve(a);
}
if (!opts.folder && !Object.keys(opts.scripts).length) {
  fail('Aufruf: node scripts/gdl-probe.mjs <Objektordner> [--set name=wert …] [--lage …] [--zeige name,…] [--koerper]\n'
    + '                              [--out <Ordner>] [--keine-bilder] [--json]\n'
    + '        node scripts/gdl-probe.mjs --3d <datei.gdl> [--2d …] [--master …] [--param Typ:name:wert …]');
}

// ---- what to run (an object folder in its project, or a test object in a temporary project) on a server of its own
const { root, src, temp } = locate({ folder: opts.folder, scripts: opts.scripts, params: opts.params });

// ---- array values: complete them from the defaults in Parameters.xml (the server replaces a whole array)
const paramsXml = existsSync(join(src, 'Parameters.xml')) ? readFileSync(join(src, 'Parameters.xml'), 'utf8') : '';
/** default of an array parameter as {row: v} or {row: {column: v}}, null for scalars and unknown names */
function xmlArrayDefault(name) {
  const m = paramsXml.match(new RegExp(`<(\\w+) Name="${name.replace(/[^\w~]/g, '')}">([\\s\\S]*?)</\\1>`, 'i'));
  if (!m || !m[2].includes('<ArrayValues')) return null;
  const isString = m[1] === 'String';
  const out = {};
  for (const [, col, row, raw] of m[2].matchAll(/<AVal(?: Column="(\d+)")? Row="(\d+)">([\s\S]*?)<\/AVal>/g)) {
    const text = raw.replace(/^<!\[CDATA\[([\s\S]*)\]\]>$/, '$1').replace(/^"([\s\S]*)"$/, '$1');
    const v = isString ? text : Number(text);
    if (col) (out[row] ??= {})[col] = v;
    else out[row] = v;
  }
  return out;
}
/** a list counts from index 1, like GDL; an object keeps its indices */
const indexed = v => (Array.isArray(v) ? Object.fromEntries(v.map((x, i) => [String(i + 1), x])) : v);
const shownSet = { ...opts.set };				// for the report: as given on the command line
const defaults = {};
for (const [k, v] of Object.entries(opts.set)) {
  if (v === null || typeof v !== 'object') continue;
  const def = xmlArrayDefault(k);
  if (!def) continue;
  defaults[k] = def;
  const merged = structuredClone(def);
  const twoDim = Object.values(def).some(r => r !== null && typeof r === 'object');
  for (const [row, rv] of Object.entries(indexed(v))) {
    const isRow = rv !== null && typeof rv === 'object';
    // a 2D array needs rows (list/object), a 1D array single values — else the array breaks silently
    if (twoDim && !isRow) fail(`--set ${k}: 2D-Array — Zeile ${row} als Liste oder Objekt angeben, z. B. '${k}={"${row}":[${JSON.stringify(rv)}]}'`);
    if (!twoDim && isRow) fail(`--set ${k}: 1D-Array — Index ${row} braucht einen einzelnen Wert`);
    merged[row] = isRow ? { ...(merged[row] ?? {}), ...indexed(rv) } : rv;
  }
  opts.set[k] = merged;
}

const { base } = await startServer(root, temp);

// ---- calculate
const q = `src=${encodeURIComponent(src)}`;
const dev = await (await fetch(`${base}/api.php?action=dev&${q}`)).json().catch(() => null);
if (!dev?.id) fail(`Kein Objekt gefunden: ${src}`);
const changed = Object.keys(opts.set).join(',');
const res = await fetch(`${base}/api.php?action=model&id=${encodeURIComponent(dev.id)}&${q}`, {
  method: 'POST', headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ values: opts.set, views: ['3d', '2d', 'ui'], ...(changed ? { changed } : {}),
    ...(Object.keys(opts.place).length ? { place: opts.place } : {}) }),
});
const model = await res.json().catch(() => null);
if (!model) fail(`Keine Antwort des Servers (HTTP ${res.status})`);

// ---- pictures and bounding box from the viewer itself
const name = basename(src);
const out = opts.out ?? join(tmpdir(), 'gdl-probe', name);
const pictures = {};
let info = null;
const bodies = model.scene?.bodies?.length ?? 0;
const planCount = (model.plan?.items?.length ?? 0) + (model.plan?.projections?.length ?? 0);
if (opts.images && (bodies || planCount)) {
  const browser = await launchBrowser();
  if (!browser) {
    console.error('Kein Browser gefunden (GDLWEB_BROWSER) — Bericht ohne Bilder.');
  } else {
    try {
      const page = await browser.newPage();
      await page.setViewport({ width: 1100, height: 850 });
      await page.goto(`${base}/?${q}&preview=1&ui=schlicht&theme=light&panel=0${cfgParam(opts.set)}`, { waitUntil: 'networkidle0' });
      await waitCalculated(page);
      // position in the wall: the viewer holds it only in the menu "Lage" — switch it like a click
      if (Object.keys(opts.place).length) {
        await page.evaluate(keys => {
          for (const k of keys) {
            const box = document.querySelector(`#place-${k}`);
            if (box && !box.checked) {
              box.checked = true;
              box.dispatchEvent(new Event('change'));
            }
          }
        }, Object.keys(opts.place));
        await waitCalculated(page);
      }
      info = await page.evaluate(() => window.gdlInfo());
      mkdirSync(out, { recursive: true });
      for (const [view, ok, file] of [['3d', bodies > 0, `${name}_3d.png`], ['2d', planCount > 0, `${name}_grundriss.png`]]) {
        if (!ok) continue;
        const url = await page.evaluate(v => window.gdlPreview(v, 1400), view);
        writeFileSync(join(out, file), Buffer.from(url.split(',')[1], 'base64'));
        pictures[view] = join(out, file);
      }
    } finally {
      await browser.close();
    }
  }
}

// ---- report
const err = (e) => (e ? `[${e.script ?? '?'} Z. ${e.line ?? '?'}] ${e.message ?? e}` : null);
// {command: count} and {command: {script, line}} (an empty one comes as [])
const unsupported = part => Object.entries(part?.unsupported ?? {})
  .map(([cmd, n]) => { const at = part.unsupportedAt?.[cmd]; return `${cmd} ×${n}${at ? ` (${at.script} Z. ${at.line})` : ''}`; }).join(', ');
const errors = [['Parameter', model.error], ['3D', model.scene?.error], ['Grundriss', model.plan?.error], ['Dialog', model.ui?.error]]
  .filter(([, e]) => e);
const warnings = model.messages?.warnings ?? [];
const prints = model.messages?.prints ?? [];
const size = info?.bounds ? info.bounds.max.map((v, i) => +(v - info.bounds.min[i]).toFixed(4)) : null;

// values: arrays come back as {index: value}; compare numbers with a tolerance
const r4 = v => (typeof v === 'number' ? +v.toFixed(4) : v);
const same = (a, b) => {
  if (a !== null && b !== null && typeof a === 'object' && typeof b === 'object') {
    const keys = new Set([...Object.keys(a), ...Object.keys(b)]);
    return [...keys].every(k => same(a[k], b[k]));
  }
  return typeof a === 'number' && typeof b === 'number' ? Math.abs(a - b) < 1e-9 : a === b;
};
const compact = v => (v !== null && typeof v === 'object' ? JSON.stringify(v) : String(v));
const row = v => Object.values(v ?? {}).map(r4);
const param = n => (model.parameters ?? []).find(p => p.name.toUpperCase() === n.toUpperCase());
/** --zeige: scalar as is, 1D array as a list, 2D array only the rows that differ from the default */
function showValue(n) {
  const p = param(n);
  if (!p) return `${n}: unbekannt`;
  const v = p.value;
  if (v === null || typeof v !== 'object') return `${p.name} = ${r4(v)}`;
  const first = Object.values(v)[0];
  if (first === null || typeof first !== 'object') return `${p.name} = [${row(v).join(', ')}]`;
  const def = defaults[p.name] ?? xmlArrayDefault(p.name) ?? {};
  const rows = Object.entries(v).filter(([k, rv]) => !same(rv, def[k]));
  return rows.length
    ? `${p.name}:\n` + rows.map(([k, rv]) => `    [${k}] ${row(rv).join(', ')}`).join('\n')
    : `${p.name}: wie Vorgabe`;
}
const shown = opts.show.map(showValue);
// --koerper: source, kind, extrusion (depth), position (translation of the placement matrix), material
const bodyList = opts.bodies ? (model.scene?.bodies ?? []).map(b => ({
  src: b.src ? `${b.src[0]} Z. ${b.src[1]}` : '?', t: b.t,
  d: Array.isArray(b.d) ? b.d.map(r4) : null,
  at: Array.isArray(b.m) && b.m.length >= 12 ? [b.m[3], b.m[7], b.m[11]].map(r4) : null,
  mat: b.mat, contours: b.contours?.length ?? null,
  // extent of each contour in the body's own system (x/y before the placement matrix): outline first, then holes
  extents: Array.isArray(b.contours) ? b.contours.map(c => {
    const xs = c.map(p => p[0]), ys = c.map(p => p[1]);
    return [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)].map(r4);
  }) : null,
})) : [];

const summary = {
  object: name, folder: src, values: shownSet, place: opts.place, ok: errors.length === 0,
  errors: errors.map(([where, e]) => ({ where, ...e })),
  parameterRounds: model.rounds,
  scene: model.scene && { bodies, cuts: model.scene.cuts?.length ?? 0, hotspots: model.scene.hotspots?.length ?? 0, unsupported: unsupported(model.scene) },
  plan: model.plan && { elements: model.plan.items?.length ?? 0, projections: model.plan.projections?.length ?? 0, hotspots: model.plan.hotspots?.length ?? 0, unsupported: unsupported(model.plan) },
  dialog: model.ui && { pages: Object.keys(model.ui.pages ?? {}).length, elements: model.ui.elements?.length ?? 0, size: [model.ui.width, model.ui.height], unsupported: unsupported(model.ui) },
  bounds: info?.bounds ?? null, size, warnings, prints, pictures,
  changedParameters: (model.parameters ?? []).filter(p => p.name in opts.set && !same(p.value, opts.set[p.name]))
    .map(p => (typeof p.value === 'object' && p.value !== null
      ? `${p.name} (Array, --zeige ${p.name})`
      : `${p.name} = ${p.value} (gesetzt ${opts.set[p.name]})`)),
  shown, bodies: bodyList,
};
if (opts.json) {
  console.log(JSON.stringify(summary, null, 2));
} else {
  const L = [];
  L.push(`GDL-Prüfstand: ${name}${Object.keys(shownSet).length ? '  mit ' + Object.entries(shownSet).map(([k, v]) => `${k}=${compact(v)}`).join(', ') : ''}`
    + (Object.keys(opts.place).length
      ? `  Lage: ${Object.keys(opts.place).map(k => ({ flipped: 'umgeklappt', mirrored: 'gespiegelt', rotated: 'gedreht' })[k]).join(', ')}`
      : ''));
  L.push(errors.length ? `FEHLER (${errors.length}):` : 'Keine Fehler.');
  for (const [where, e] of errors) L.push(`  ${where}: ${err(e)}`);
  if (summary.changedParameters.length) L.push(`Vom Parameter-Skript korrigiert: ${summary.changedParameters.join('; ')}`);
  if (summary.scene) L.push(`3D: ${summary.scene.bodies} Körper, ${summary.scene.cuts} Schnitte, ${summary.scene.hotspots} Hotspots${summary.scene.unsupported ? ' — nicht umgesetzt: ' + summary.scene.unsupported : ''}`);
  if (size) L.push(`   Außenmaße x/y/z: ${size.map(v => v.toFixed(3)).join(' / ')} m  (von ${info.bounds.min.map(v => v.toFixed(3)).join(', ')} bis ${info.bounds.max.map(v => v.toFixed(3)).join(', ')})`);
  if (summary.plan) L.push(`Grundriss: ${summary.plan.elements} Elemente, ${summary.plan.projections} PROJECT2, ${summary.plan.hotspots} Hotspots${summary.plan.unsupported ? ' — nicht umgesetzt: ' + summary.plan.unsupported : ''}`);
  if (summary.dialog) L.push(`Dialog: ${summary.dialog.pages} Seiten, ${summary.dialog.elements} Elemente, ${summary.dialog.size.join(' × ')} px${summary.dialog.unsupported ? ' — nicht umgesetzt: ' + summary.dialog.unsupported : ''}`);
  if (warnings.length) {
    L.push(`Warnungen (${warnings.length}):`);
    for (const w of warnings.slice(0, 25)) L.push(`  ${err(w)}`);
    if (warnings.length > 25) L.push(`  … ${warnings.length - 25} weitere (--json)`);
  }
  if (prints.length) {
    L.push(`PRINT (${prints.length}):`);
    for (const p of prints.slice(0, 25)) L.push(`  [${p.script ?? '?'} Z. ${p.line ?? '?'}] ${p.text ?? p}`);
  }
  if (shown.length) {
    L.push('Werte nach dem Parameter-Skript:');
    for (const s of shown) L.push(`  ${s}`);
  }
  if (opts.bodies) {
    L.push(`Körper (${bodyList.length}):`);
    for (const b of bodyList) {
      L.push(`  [${b.src}] ${b.t}${b.d ? `  Tiefe ${b.d.join('/')}` : ''}${b.at ? `  bei ${b.at.join(', ')}` : ''}`
        + `${b.mat ? `  Mat ${b.mat}` : ''}${b.contours !== null ? `  Konturen ${b.contours}` : ''}`);
      if (b.extents) L.push(`      ${b.extents.map(([x1, x2, y1, y2], n) => `${n ? 'Loch' : 'Umriss'} x ${x1}…${x2} y ${y1}…${y2}`).join(' | ')}`);
    }
  }
  for (const [view, file] of Object.entries(pictures)) L.push(`Bild ${view === '3d' ? '3D' : 'Grundriss'}: ${file}`);
  console.log(L.join('\n'));
}
process.exit(errors.length ? 2 : 0);
