// GDL Viewer: object selection, settings dialog, parameter list, 3D view and floor plan.
//
// Addressing (also for embedding, e.g. an iframe on a web page):
//   ?gsm=<GSM name>        show this object (name as in Archicad, without .gsm)
//   ?gsm=<name>,<name>…    offer only these objects in the selection
//   ?lib=<library id>      offer only the objects of this library
//   ?embed=1               embedded on a web page (no address updates; kompakt variant unless ?ui=)
//   ?ui=voll|kompakt|schlicht interface variant: voll = everything (standalone, VS Code); kompakt = areas
//                          interface, parameters, info; schlicht (selfGDL) = the view with a small bar,
//                          settings fold out, hints in a drawer
//   ?theme=light|dark      interface colours (embedding pages can switch it later by
//                          postMessage({ type: 'gdl-viewer:theme', theme }))
//   ?start=auto|3d|2d|dialog   first view; auto: 3D if the object has bodies, else the floor
//                          plan, else only the settings dialog (default)
//   ?id=<object id>        internal id (alternative to gsm)
//   ?src=auto|<folder>     local live preview (server/bin/dev-viewer.sh): sources straight from
//                          02_source, recalculated on every save; auto = last saved object

import './fonts';
import { fetchAttributes, fetchDev, fetchModel, fetchSyncStatus, imageUrl, listObjects, setExtraParams, sourceProblems, uploadFolder, type DevInfo, type ModelRequest, type ObjectInfo, type Placement } from './api';
import { renderDialog } from './dialog';
import { renderPageNav } from './pageNav';
import { initObjectPicker } from './objectPicker';
import { lang, locale, setLang, t, translateDom } from './i18n';

translateDom(); // static texts of index.html (English: i18n.ts)
import { renderParams } from './paramPanel';
import { PlanView, setPlanImageUrl } from './planView';
import { buildScene } from './sceneBuilder';
import type { AttributeCatalogue, Dialog, Hotspot, ModelResponse, OutputFile, Param, ParamRef, Plan, PlanFill, PlanItem, Scene, ScriptLine } from './types';
import { collectTriangles, footprintLoops, labelLoops, modelEdges, place, sectionLoops, sectionLoopsByColor, viewMatrix, visibleSegments, wireSegments, type HeightField, type Loop, type Seg2 } from './projection';
import type * as THREE from 'three';
import { export3dModel, export3dPdf, export3dPng, exportPlanPdf, exportPlanPng, planPngUrl, type ModelFormat } from './export';
import { LIGHT_PRESETS, Viewer, type DimSpec, type Lighting } from './viewer';
import { SECTION_DEFAULT, type SectionSettings } from './section';
import { wallItems } from './wallPlan';

const $ = <T extends HTMLElement>(sel: string) => document.querySelector(sel) as T;

// debug switches: ?nocuts=1 (skip boolean cuts), ?view=top|front|side|iso
const query = new URLSearchParams(location.search);
/** api.php?action=health, asked once: version (status bar) and features (folder upload); null when unreachable */
const health: Promise<{ name?: string; version?: string; features?: { upload?: boolean } } | null> =
  fetch('/api.php?action=health').then(r => r.json()).catch(() => null);
const debugCuts = query.get('nocuts') !== '1';
const debugView = query.get('view') ?? '';
const embedded = query.get('embed') === '1';
if (embedded) document.body.classList.add('embed');
type UiMode = 'voll' | 'kompakt' | 'schlicht';
const uiParam = query.get('ui');
const uiMode: UiMode = uiParam === 'voll' || uiParam === 'kompakt' || uiParam === 'schlicht' ? uiParam : embedded ? 'kompakt' : 'voll';
document.body.classList.add(`ui-${uiMode}`);
// stacked layout (see applyStack)
const stackMode = query.get('layout') === 'stapel' || (query.get('layout') !== 'normal' && vscodeHost() !== null);
const stack = { ui: true, '3d': true, '2d': true };
try {
  Object.assign(stack, JSON.parse(localStorage.getItem('gdlweb.stack') ?? '{}'));
} catch {
  // storage blocked or broken: all three
}

const viewer = new Viewer($('#view3d'));

const THEME_KEY = 'gdlweb.theme';

/**
 * Light/dark interface: ?theme=, else the last choice in this browser (button / key T), else the system
 * setting; the embedding page may switch it. The object's own dialog and the floor plan stay light.
 */
function applyTheme(theme: string | null): void {
  let stored: string | null = null;
  try { stored = localStorage.getItem(THEME_KEY); } catch { /* storage blocked */ }
  const pick = theme ?? stored;
  const t = pick === 'light' || pick === 'dark' ? pick : (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  document.documentElement.dataset.theme = t;
  viewer.setTheme(t);
}

function toggleTheme(): void {
  const t = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  try { localStorage.setItem(THEME_KEY, t); } catch { /* storage blocked: for this page only */ }
  applyTheme(t);
}
applyTheme(query.get('theme'));
window.addEventListener('message', e => {
  // only the page this viewer is embedded in; the message carries nothing but the theme name
  if (e.source !== window.parent || e.source === window) return;
  const d = e.data as { type?: string; theme?: string } | null;
  // '…web-viewer:theme' is the former message name, still sent by pages that embed the viewer
  if (d && (d.type === 'gdl-viewer:theme' || d.type === 'gdl-web-viewer:theme')) applyTheme(d.theme ?? null);
});

const planView = new PlanView($('#planport'));
setPlanImageUrl(name => imageUrl(objectId, name));
let activeView: '3d' | '2d' = '3d';
let lastPlan: Plan | null = null;
let lastBodies = 0;
let devInfo: DevInfo | null = null;
let lastHotspots: Hotspot[] = [];
/** display stack: wall piece, hotspots, dimensions (toggle buttons) */
// ?preview=1: preview pictures (client/scripts/make-previews.mjs) — the object alone, without the wall piece
const previewMode = query.get('preview') === '1';
const display = { wall: !previewMode, hotspots: false, dims: false };
const hotspotsOn = () => display.hotspots;

function showPlan(): void {
  // shown alone or, stacked, below the 3D view
  if (!lastPlan || $('#planport').hidden) return;
  renderPlan(lastPlan);
}

const projected = new WeakMap<Plan, { items: PlanItem[]; hotspots: Plan['hotspots'] }>();

/**
 * PROJECT2: the projected models underneath the 2D-script items (projection.ts). Per call: its model
 * (PARAMETERS set) turned into the view of its projection code and angle, per slice (PROJECT2{4}: between
 * its cut heights) the parts 1 cut polygons, 2 cut edges, 4 view polygons, 8 view edges; plain PROJECT2 = 15.
 * Modifier 32: 2D attributes of the call (2048: only the view part, 4096: only the cut part), otherwise
 * those of the 3D script. Placed in the 2D system of the call.
 * Without projection models from the server: the old top-view picture.
 */
function renderPlan(plan: Plan): void {
  // door/window: the wall piece underneath everything (switch "Wand")
  const wall = plan.wall && display.wall ? wallItems(plan) : [];
  if (!plan.projections.length) {
    drawPlan(wall.length ? { ...plan, items: [...wall, ...plan.items] } : plan, null);
    return;
  }
  if (!plan.projectionScenes) {
    drawPlan(wall.length ? { ...plan, items: [...wall, ...plan.items] } : plan, viewer.topView());
    return;
  }
  let done = projected.get(plan);
  if (!done) {
    const items: PlanItem[] = [];
    // view lines first, cut lines on top (Archicad, Lauf 4b: PROJECT2{4} — the cut edges of the lower
    // slice cover the coinciding view edges of the upper one)
    const lines: PlanItem[] = [];
    const cutLines: PlanItem[] = [];
    const hotspots: Plan['hotspots'] = [];
    type Model = {
      group: THREE.Group; tris: ReturnType<typeof collectTriangles>; edges: ReturnType<typeof modelEdges>; field?: HeightField | null;
      visible?: Seg2[]; cuts?: Loop[]; cutsByColor?: Map<string, Loop[]>; footprint?: Loop[]; surfaces?: { color: string; loops: Loop[] }[];
    };
    // line in the pen of the 3D body (3D attributes): colour and width from the attribute catalogue
    const penStroke = (pen: number) => {
      const c = catalogue?.pens.find(x => x.idx === pen);
      const hex = c ? `#${c.color.map(v => Math.round(v * 255).toString(16).padStart(2, '0')).join('')}` : '#000000';
      return { color: hex, width: c?.width ?? 0.13, lineType: 1 };
    };
    const models = new Map<string, Model>();
    const model = (k: number, view: THREE.Matrix4, lower: number | null, upper: number | null, key: string): Model => {
      let m = models.get(key);
      if (!m) {
        const sc = plan.projectionScenes![k];
        let { bodies, cuts } = sc;
        if (lower !== null || upper !== null) {
          // PROJECT2{4} slice: cut planes parallel to x-y; the upper one makes cut polygons, the lower
          // one normal surfaces; the cut faces take the material of the body
          cuts = [...cuts];
          const extra: number[] = [];
          if (upper !== null) {
            extra.push(cuts.length);
            cuts.push({ t: 'plane', point: [0, 0, upper], normal: [0, 0, 1], mat: '*', section: true });
          }
          if (lower !== null) {
            extra.push(cuts.length);
            cuts.push({ t: 'plane', point: [0, 0, lower], normal: [0, 0, -1], mat: '*', section: false });
          }
          bodies = bodies.map(b => (b.t === 'lines' ? b : { ...b, cuts: [...(b.cuts ?? []), ...extra] }));
        }
        const { group } = buildScene({ bodies, cuts, materials: sc.materials } as Scene, { cuts: true, markSections: true });
        group.matrixAutoUpdate = false;
        group.matrix.copy(view);
        const tris = collectTriangles(group);
        m = { group, tris, edges: modelEdges(tris) };
        models.set(key, m);
      }
      return m;
    };
    // transparent surfaces (opacity < 0.5) hide nothing when the call allows transparency
    const opaqueOnly = <T,>(m: Model, on: boolean, f: () => T): T => {
      const hidden: THREE.Object3D[] = [];
      if (on) {
        m.group.traverse(o => {
          const mesh = o as THREE.Mesh;
          if (!mesh.isMesh || !mesh.visible) return;
          const mats = Array.isArray(mesh.material) ? mesh.material : [mesh.material];
          if (mats.every(x => x.opacity < 0.5)) { mesh.visible = false; hidden.push(mesh); }
        });
      }
      try { return f(); } finally { for (const o of hidden) o.visible = true; }
    };
    for (const p of plan.projections) {
      const k = p.scene ?? 0;
      const view = viewMatrix(p.method, p.angle);
      const mat = p.m ?? [1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0];
      const stroke = p.stroke ?? { color: '#000000', width: 0.13, lineType: 1 };
      const fill = p.fill ?? { pattern: null, color: '#000000', background: '#ffffff' };
      // older answers without slices: one slice from mask and status
      const slices = p.slices ?? [{ method: (p.mask & 3) || 2, mods: p.mask & ~3, parts: (p.status ?? 15) & 15, lower: null, upper: null, cut: { fill, stroke }, view: { fill, stroke } }];
      const trans = p.transparent === true;
      const placeLoops = (loops: Loop[]) => loops.map(l => l.map(([x, y]) => place(mat, x, y)));
      const polygon = (loops: Loop[], f: PlanFill) => {
        if (!loops.length) return;
        const placed = placeLoops(loops);
        items.push({ t: 'path', pts: placed.flat(), loops: placed, closed: true, fill: f });
      };
      const solid = (color: string): PlanFill => ({ pattern: null, color, background: color });
      for (const sl of slices) {
        if (sl.method === 0) continue;
        const m = model(k, view, sl.lower, sl.upper, `${k}|${p.method}|${p.angle}|${sl.lower}|${sl.upper}`);
        const fieldOf = () => (m.field === undefined ? (m.field = opaqueOnly(m, trans, () => viewer.heightField(m.group))) : m.field);
        const local = (sl.mods & 32) !== 0;
        const localCut = local && !(sl.mods & 2048);
        const localView = local && !(sl.mods & 4096);
        // polygons only in shading mode (and hidden lines with polygon, {4}); polygons first (underneath)
        // ASSUMPTION: method 4 like 3 for the polygons — its effect on other slices is not modelled
        const shaded = sl.method === 3 || sl.method === 4;
        if (shaded && sl.parts & 4) {
          if (localView) {
            const f = fieldOf();
            if (f) polygon(m.footprint ??= footprintLoops(f), sl.view.fill);
          } else {
            m.surfaces ??= opaqueOnly(m, trans, () => {
              const map = viewer.surfaceMap(m.group);
              if (!map) return [];
              return [...labelLoops(map, map.id).entries()].map(([n, loops]) => ({ color: map.colors.get(n) ?? '#bfbfbf', loops }));
            });
            for (const sf of m.surfaces) polygon(sf.loops, solid(sf.color));
          }
        }
        // cut polygons: 2D fill of the call, otherwise the surface of the cut (Reference: from Archicad 20
        // the cover fill of the outer surfaces — the viewer has the surface colour)
        if (shaded && sl.parts & 1) {
          if (localCut) polygon(m.cuts ??= sectionLoops(m.tris), sl.cut.fill);
          else for (const [color, loops] of (m.cutsByColor ??= sectionLoopsByColor(m.tris))) polygon(loops, solid(color));
        }
        if (sl.parts & (2 | 8)) {
          let segs: Seg2[];
          if (sl.method === 1) {
            segs = wireSegments(m.edges);
          } else {
            const f = fieldOf();
            segs = m.visible ??= f ? visibleSegments(m.edges, f) : wireSegments(m.edges);
          }
          for (const [x1, y1, x2, y2, cls, pen, src] of segs) {
            if (!(sl.parts & (cls ? 2 : 8))) continue;
            const own = cls ? localCut : localView;
            (cls ? cutLines : lines).push({ t: 'path', pts: [place(mat, x1, y1), place(mat, x2, y2)], closed: false, stroke: own ? (cls ? sl.cut.stroke : sl.view.stroke) : penStroke(pen), ...(src ? { src } : {}) });
          }
        }
      }
      // 3D hotspots as static 2D hotspots
      if (p.hotspots) {
        for (const h of plan.projectionScenes[k]?.hotspots ?? []) {
          const e = view.elements, [x, y, z] = [h[0] ?? 0, h[1] ?? 0, h[2] ?? 0];
          hotspots.push({ p: place(mat, e[0] * x + e[4] * y + e[8] * z + e[12], e[1] * x + e[5] * y + e[9] * z + e[13]), type: 0, hidden: false });
        }
      }
    }
    items.push(...lines, ...cutLines);
    for (const m of models.values()) m.group.traverse(o => (o as THREE.Mesh).geometry?.dispose());
    done = { items, hotspots };
    projected.set(plan, done);
  }
  drawPlan({ ...plan, items: [...wall, ...done.items, ...plan.items], hotspots: [...plan.hotspots, ...done.hotspots] }, null);
}

/** The floor plan with the dimensions of the display stack on top. */
function drawPlan(plan: Plan, projection: ReturnType<Viewer['topView']> | null): void {
  planView.render(display.dims ? { ...plan, items: [...plan.items, ...planDimensions(plan)] } : plan, catalogue, projection);
}

/**
 * Dimensions in the floor plan (accent colour of the light paper): doors/windows A below the wall,
 * other objects width and depth of what the plan draws.
 */
function planDimensions(plan: Plan): PlanItem[] {
  const xs: number[] = [];
  const ys: number[] = [];
  for (const it of plan.items) {
    if (it.t === 'path') for (const [x, y] of it.pts) { xs.push(x); ys.push(y); }
    else if (it.t === 'text') { xs.push(it.x); ys.push(it.y); }
  }
  if (!xs.length) return [];
  const [x0, x1, y0, y1] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
  const off = Math.min(0.4, Math.max(0.1, Math.max(x1 - x0, y1 - y0) * 0.08));
  const color = '#2463eb';
  const stroke = { color, width: 0.18, lineType: 1 };
  const size = Math.min(0.125, off * 0.55); // at most 2,5 mm at 1:50, smaller for small objects
  const out: PlanItem[] = [];
  const dim = (ax: number, ay: number, bx: number, by: number, tx: number, ty: number, label: string, anchor: number, angle: number) => {
    const t = off * 0.3;
    const [nx, ny] = ay === by ? [0, t] : [t, 0];
    out.push({ t: 'path', pts: [[ax, ay], [bx, by]], closed: false, stroke });
    out.push({ t: 'path', pts: [[ax - nx, ay - ny], [ax + nx, ay + ny]], closed: false, stroke });
    out.push({ t: 'path', pts: [[bx - nx, by - ny], [bx + nx, by + ny]], closed: false, stroke });
    out.push({ t: 'text', x: tx, y: ty, text: label, size, font: 'IBM Plex Mono', anchor, face: 0, angle, color });
  };
  const a = lastParams.find(p => p.name.toUpperCase() === 'A')?.value;
  if (!$('#place-menu').hidden && typeof a === 'number') {
    const y = (plan.wall ? Math.min(plan.wall.bottom, y0) : y0) - off;
    dim(-a / 2, y, a / 2, y, 0, y - off * 0.25, `A = ${de3(a)}`, 2, 0);
    return out;
  }
  const yb = y0 - off;
  dim(x0, yb, x1, yb, (x0 + x1) / 2, yb - off * 0.25, de3(x1 - x0), 2, 0);
  const xr = x1 + off;
  // turned by 90°: the top of the text faces the line (anchor 2, top centre)
  dim(xr, y0, xr, y1, xr + off * 0.25, (y0 + y1) / 2, de3(y1 - y0), 2, 90);
  return out;
}
const objectSelect = $<HTMLSelectElement>('#object');
initObjectPicker(objectSelect); // search in the object choice
const paramsHost = $('#tab-par');
const status = $('#status');
const busy = $('#busy');

let objectId = '';
let objectName = '';
let values: Record<string, unknown> = {};
/** values of the object without any change (first answer for an empty request) — base of the configuration link */
let defaults: Record<string, unknown> | null = null;
let requestNo = 0;
let catalogue: AttributeCatalogue | null = null;
let lastParams: Param[] = [];
let lastDialog: Dialog | null = null;
let pageOverride: number | null = null;

const dialogHost = $('#dialog-host');
const pageNav = $('#pagenav');

/**
 * Panel 464 px (design), wider for a wider settings dialog (e.g. 775 px); the 3D view keeps at
 * least 420 px beside rail and panel — the dialog is scaled down then. 40 px = padding of the tab (2 × 12),
 * border, scrollbar.
 */
function fitPanel(dialogWidth: number): void {
  const want = Math.min(Math.max(464, dialogWidth + 40), Math.max(300, window.innerWidth - 64 - 420));
  document.documentElement.style.setProperty('--panel-w', `${want}px`);
}

function showDialog(): void {
  fitPanel(lastDialog?.width ?? 0);
  if (!lastDialog) {
    dialogHost.textContent = t('Dieses Objekt hat kein Interface-Skript.');
    renderPageNav(pageNav, null, 0, name => imageUrl(objectId, name), () => {});
    return;
  }
  const d = lastDialog;
  const page = pageOverride ?? d.currentPage;
  const go = (target: number) => {
    // UI_CURRENT_PAGE with a parameter (gs_ui_current_page): Archicad sets it when the page changes and runs the
    // script again — pages built only "IF gs_ui_current_page = UIpage" (seen in door macros) need that
    const holder = d.pageParam ? lastParams.find(x => x.name.toUpperCase() === d.pageParam!.toUpperCase()) : undefined;
    if (holder) {
      pageOverride = null;
      values[holder.name] = target;
      void load();
      return;
    }
    pageOverride = target;
    showDialog();
  };
  renderPageNav(pageNav, d, page, name => imageUrl(objectId, name), go);
  renderDialog(dialogHost, d, page, lastParams, catalogue, name => imageUrl(objectId, name), {
    change: (ref, value) => changeParam(ref, value),
    changeMany: changes => changeParams(changes),
    button: id => {
      pageOverride = null;
      record([]);
      void load({ button: id });
    },
    // UI_NEXT / UI_PREV buttons inside the dialog: the neighbouring page in page order, like ◀ ▶ above
    page: step => {
      const ids = Object.keys(d.pages).map(Number).sort((a, b) => a - b);
      const at = ids.indexOf(page);
      const target = at < 0 ? undefined : ids[at + step];
      if (target !== undefined) go(target);
    },
  });
  const title = $('#dialog-title');
  // the dialog title of the object (often name, version, date); the object name if it has none
  title.textContent = d.error ? t('Interface-Skript: {m}', { m: d.error.message }) : (d.title || objectName);
  title.classList.toggle('error', Boolean(d.error));
}

/** Several parameters at once (free hotspot editing two lengths): set all, recalculate once. */
function changeParams(changes: { ref: ParamRef; value: number }[]): void {
  if (changes.length === 1) {
    changeParam(changes[0].ref, changes[0].value);
    return;
  }
  record(changes.map(c => lastParams.find(x => x.name.toUpperCase() === c.ref.name.toUpperCase())?.name ?? c.ref.name));
  // the parameter script sees every edited name (AC 27 reports both of a free hotspot, reference run 12)
  const names: string[] = [];
  for (const { ref, value } of changes) {
    const p = lastParams.find(x => x.name.toUpperCase() === ref.name.toUpperCase());
    if (!p) continue;
    if (!names.includes(p.name)) names.push(p.name);
    if (!ref.idx.length) {
      values[p.name] = value;
      continue;
    }
    const arr = structuredClone(values[p.name] ?? {}) as Record<string, unknown>;
    if (ref.idx.length === 1) arr[String(ref.idx[0])] = value;
    else ((arr[String(ref.idx[0])] ??= {}) as Record<string, unknown>)[String(ref.idx[1])] = value;
    values[p.name] = arr;
  }
  if (names.length) void load({ changed: names.join(',') });
}

function changeParam(ref: ParamRef, value: number | string): void {
  const p = lastParams.find(x => x.name.toUpperCase() === ref.name.toUpperCase());
  if (!p) return;
  record([p.name]);
  if (!ref.idx.length) {
    void load({ changed: p.name, value });
    return;
  }
  // one element of an array parameter: send the whole array
  const arr = structuredClone(values[p.name] ?? {}) as Record<string, unknown>;
  if (ref.idx.length === 1) arr[String(ref.idx[0])] = value;
  else ((arr[String(ref.idx[0])] ??= {}) as Record<string, unknown>)[String(ref.idx[1])] = value;
  values[p.name] = arr;
  void load({ changed: p.name });
}

// ---- frame: status bar, chips, panel areas

let lastBuild: Date | null = null;

/** Status bar: parts side by side (mono: measured times); error colours the whole line. */
function setStatus(parts: (string | { mono: string })[], error = false): void {
  status.replaceChildren(...parts.filter(Boolean).map(p => Object.assign(document.createElement('span'), typeof p === 'string'
    ? { textContent: p }
    : { textContent: p.mono, className: 'mono' })));
  status.classList.toggle('error', error);
  // sources that could not be read stay visible next to every result (local viewer only, see api.ts)
  if (sourceProblems.length) {
    status.append(Object.assign(document.createElement('span'), {
      className: 'src-problem',
      textContent: `⚠ ${sourceProblems.length === 1 ? sourceProblems[0] : `${sourceProblems.length} Quellen nicht lesbar: ${sourceProblems.join(' · ')}`}`,
      title: sourceProblems.join('\n'),
    }));
  }
}

/** German number with three decimals, like Archicad's metre display ("2,500"). */
const de3 = (v: number) => v.toLocaleString(locale, { minimumFractionDigits: 3, maximumFractionDigits: 3, useGrouping: false });

/** Chip "A × B m" for objects with the length parameters A and B. */
function showSizeChip(): void {
  const chip = $('#chip-size');
  const a = lastParams.find(p => p.name.toUpperCase() === 'A');
  const b = lastParams.find(p => p.name.toUpperCase() === 'B');
  const ok = typeof a?.value === 'number' && typeof b?.value === 'number';
  chip.hidden = !ok;
  if (ok) chip.textContent = `${de3(a!.value as number)} × ${de3(b!.value as number)} m`;
}

type Tab = 'ui' | 'par' | 'hin' | 'ver' | 'info';
let activeTab: Tab = 'ui';
const TAB_TITLES: Record<Tab, string> = { ui: t('Oberfläche'), par: t('Parameter'), hin: t('Hinweise'), ver: t('Verlauf'), info: t('Objektinfo') };

/** Hints of the last answer, for the badge and the subtitle (filled by showMessages). */
let hintCounts = { warnings: 0, infos: 0 };

function updatePanelTitle(): void {
  $('#panel-title').textContent = TAB_TITLES[activeTab];
  // the same count as "Alle n" in the parameter area: without titles and separators
  const visible = lastParams.filter(p => !p.hidden && p.type !== 'Title' && p.type !== 'Separator').length;
  $('#panel-sub').textContent = {
    ui: t('Interface-Skript'),
    par: t('{n} Parameter', { n: visible }),
    hin: t('{w} Warnungen · {i} Infos', { w: hintCounts.warnings, i: hintCounts.infos }),
    ver: t('{n} Änderungen', { n: edits.past.length }),
    info: objectName,
  }[activeTab];
  const changed = Object.keys(configuration()).length;
  const bp = $('#badge-par');
  bp.hidden = changed === 0;
  bp.textContent = String(changed);
}

function setTab(tab: Tab): void {
  activeTab = tab;
  document.querySelectorAll<HTMLButtonElement>('.rail-item, .panel-tabs button').forEach(b => b.classList.toggle('on', b.dataset.tab === tab));
  // plain variant: the hints live in their drawer, not among the panel areas
  for (const t of ['ui', 'par', 'hin', 'ver', 'info'] as Tab[]) if (!(uiMode === 'schlicht' && t === 'hin')) $(`#tab-${t}`).hidden = t !== tab;
  if (tab === 'ui') showDialog();
  updatePanelTitle();
}

function panelOpen(): boolean {
  return !document.body.classList.contains('panel-closed');
}

/** Panel open/closed; remembered in this browser and, in VS Code, for the next object. */
function setPanelOpen(open: boolean, remember = true): void {
  if (stackMode && stack.ui !== open) {
    stack.ui = open;
    applyStack();
    return;
  }
  document.body.classList.toggle('panel-closed', !open);
  $('#panel-open').hidden = open;
  $('#panel-open-sep').hidden = open;
  $('#settings-toggle').setAttribute('aria-pressed', String(open));
  if (open) showDialog(); // was laid out at width 0 while hidden
  if (!remember) return;
  try { localStorage.setItem('gdlweb.sideHidden', open ? '0' : '1'); } catch { /* storage blocked */ }
  const host = vscodeHost();
  if (host) window.parent.postMessage({ type: 'gdl-viewer:panel', hidden: !open }, host);
}

/** Rail: a click selects the area; on the active one it folds the panel, on a folded panel it opens it. */
function railClick(tab: Tab): void {
  if (tab === activeTab && panelOpen()) {
    setPanelOpen(false);
    return;
  }
  setTab(tab);
  if (!panelOpen()) setPanelOpen(true);
}

// ---- history of changes: each step keeps the whole set of values before and after it, because the
// parameter script often changes further parameters along with the one that was edited

type Edit = { time: Date; keys: string[]; before: Record<string, unknown>; after: Record<string, unknown> };
const edits = { past: [] as Edit[], future: [] as Edit[] };
/** set before a change is sent: the answer is compared with these values and becomes a history step */
let recording: { keys: string[]; before: Record<string, unknown> } | null = null;

function record(keys: string[]): void {
  recording = { keys, before: structuredClone(values) };
}

function finishRecording(): void {
  if (!recording) return;
  const { keys, before } = recording;
  recording = null;
  const changed = Object.keys({ ...before, ...values }).filter(k => JSON.stringify(before[k]) !== JSON.stringify(values[k]));
  if (!changed.length) return;
  // the edited parameter first, then what the parameter script changed along with it
  const order = [...keys.filter(k => changed.includes(k)), ...changed.filter(k => !keys.includes(k))];
  edits.past.push({ time: new Date(), keys: order, before, after: structuredClone(values) });
  edits.future = [];
  showHistory();
}

function undo(): void {
  const e = edits.past.pop();
  if (!e) return;
  edits.future.push(e);
  values = structuredClone(e.before);
  void load();
  showHistory();
}

function redo(): void {
  const e = edits.future.pop();
  if (!e) return;
  edits.past.push(e);
  values = structuredClone(e.after);
  void load();
  showHistory();
}

function clearHistory(): void {
  edits.past = [];
  edits.future = [];
  recording = null;
  showHistory();
}

/** Value as the history shows it: lengths and other reals with three decimals, lists of values shortened. */
function shown(v: unknown, type = ''): string {
  if (typeof v === 'number') return ['Integer', 'Boolean', 'Material', 'BuildingMaterial', 'PenColor', 'FillPattern', 'LineType', 'Profile'].includes(type) || (!type && Number.isInteger(v)) ? String(v) : de3(v);
  if (v === undefined || v === null) return '–';
  if (typeof v === 'object') return '[…]';
  return String(v);
}

function showHistory(): void {
  $<HTMLButtonElement>('#undo').disabled = edits.past.length === 0;
  $<HTMLButtonElement>('#redo').disabled = edits.future.length === 0;
  const host = $('#tab-ver');
  const bar = document.createElement('div');
  bar.className = 'bar';
  const b1 = Object.assign(document.createElement('button'), { type: 'button', className: 'btn md', textContent: t('Rückgängig'), disabled: !edits.past.length });
  const b2 = Object.assign(document.createElement('button'), { type: 'button', className: 'btn md', textContent: 'Wiederholen', disabled: !edits.future.length });
  b1.addEventListener('click', undo);
  b2.addEventListener('click', redo);
  bar.append(b1, b2, Object.assign(document.createElement('span'), { className: 'grow' }),
    Object.assign(document.createElement('span'), { className: 'note', textContent: t('{n} Änderungen', { n: edits.past.length }) }));
  const rows = [...edits.past].reverse().map(e => {
    const row = document.createElement('div');
    row.className = 'hist-row';
    const key = e.keys[0];
    const p = lastParams.find(x => x.name === key);
    const head = document.createElement('div');
    head.append(p?.description || key, ' ', Object.assign(document.createElement('span'), { className: 'mono key', textContent: key }));
    if (e.keys.length > 1) head.append(Object.assign(document.createElement('span'), { className: 'more', textContent: ` ${t('+{n} weitere', { n: e.keys.length - 1 })}` }));
    const change = document.createElement('div');
    change.className = 'change mono';
    change.append(Object.assign(document.createElement('s'), { textContent: shown(e.before[key], p?.type) }), Object.assign(document.createElement('span'), { className: 'arrow', textContent: '→' }), shown(e.after[key], p?.type));
    const body = document.createElement('div');
    body.append(head, change);
    row.append(Object.assign(document.createElement('span'), { className: 'mono time', textContent: e.time.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' }) }), body);
    return row;
  });
  host.replaceChildren(bar, ...(rows.length ? rows : [Object.assign(document.createElement('div'), { className: 'empty', textContent: t('Noch keine Änderungen.') })]));
  if (activeTab === 'ver') updatePanelTitle();
}

/** wall build-up around doors/windows; remembered in this browser */
let wallPreset = (() => {
  try {
    return localStorage.getItem('gdlweb.wall') ?? '';
  } catch {
    return '';
  }
})();

/** position of a door/window in the wall (menu "Lage"); held for this page */
const placement: Placement = { mirrored: false, rotated: false, flipped: false, elevation: 0, sill: null };

/** Selection of the wall build-up: only for doors and windows. */
function showWallPresets(walls: ModelResponse['walls']): void {
  const sel = $<HTMLSelectElement>('#wall-preset');
  $('#wall-card').hidden = !walls;
  if (!walls) return;
  if (sel.options.length !== walls.choices.length) {
    sel.replaceChildren(...walls.choices.map(c => new Option(`${c.name}`, c.id)));
  }
  sel.value = walls.current;
}

async function load(req: ModelRequest = {}): Promise<void> {
  const no = ++requestNo;
  busy.hidden = false;
  try {
    const t0 = performance.now();
    const fresh = Object.keys(values).length === 0;
    // reveal depth 0 is a choice as well (the object's AC_wido_sill may differ)
    const place = placement.mirrored || placement.rotated || placement.flipped || placement.elevation > 0 || placement.sill !== null
      ? { place: placement } : {};
    const res = await fetchModel(objectId, { values, views: ['3d', '2d', 'ui'], ...(wallPreset ? { wall: wallPreset } : {}), ...place, ...req });
    if (no !== requestNo) return; // a newer request is on its way
    const tServer = Math.round(performance.now() - t0);

    values = Object.fromEntries(res.parameters.filter((p: Param) => p.value !== null).map((p: Param) => [p.name, p.value]));
    if (fresh && !req.changed && req.button === undefined) defaults = structuredClone(values);
    finishRecording();
    syncAddress();
    lastParams = res.parameters;
    lastDialog = res.ui;
    renderParams(paramsHost, res.parameters, defaults, {
      change: (name, value) => {
        record([name]);
        void load({ changed: name, value });
      },
      reset: name => {
        if (!defaults) return;
        record([name]);
        values[name] = structuredClone(defaults[name]);
        void load({ changed: name });
      },
      resetAll,
    }, catalogue);
    showDialog();

    const scene = res.scene!;
    const { group, stats } = buildScene(scene, { cuts: debugCuts, imageUrl: name => imageUrl(objectId, name) });
    lastBodies = stats.bodies;
    viewer.setModel(group);
    viewer.setEdges($<HTMLInputElement>('#edges').checked);
    viewer.setWallVisible(display.wall);
    showInfo(res);
    const unknown = unknownCommands(res);
    showMessages(res, unknown);
    notifyHost(res, unknown);
    $('#wall-toggle').hidden = !scene.bodies.some(b => b.wall) && !res.plan?.wall;
    showWallPresets(res.walls);
    $('#place-menu').hidden = !res.walls;
    // empty field: the object's reveal depth as a hint
    $<HTMLInputElement>('#place-sill').placeholder = res.place?.sillUsed !== undefined ? String(res.place.sillUsed) : '';
    showSizeChip();
    updatePanelTitle();
    if (display.dims) viewer.setDimensions(dimensionSpec());
    lastPlan = res.plan;
    lastHotspots = scene.hotspots ?? [];
    viewer.setHotspots(lastHotspots, hotspotsOn());
    showPlan();

    const unsupported = unknown.map(u => `${u.cmd}×${u.n}`).join(', ');
    const err = res.error ?? scene.error ?? res.plan?.error ?? null;
    const where = err ? (err.line ? t('{s}-Skript, Zeile {line}', { s: err.script, line: err.line }) : t('{s}-Skript', { s: err.script })) : '';
    lastBuild = new Date();
    // embedded: no developer figures, only problems
    if (embedded) {
      setStatus(err ? [t('Darstellung unvollständig ({s}-Skript)', { s: err.script })] : [], Boolean(err));
      document.querySelector('.app')?.classList.toggle('no-status', !err && !(uiMode === 'schlicht' && hints.length));
      return;
    }
    const ms = (v: number) => v.toLocaleString(locale, { maximumFractionDigits: 1 });
    setStatus([
      devInfo ? t('Live · {project} · gespeichert {time}', { project: devInfo.project, time: new Date(devInfo.stamp * 1000).toLocaleTimeString(locale) }) : '',
      err ? t('Fehler im {where}: {m}', { where, m: err.message }) : t('{n} Körper', { n: stats.bodies }),
      t('{n} geschnitten', { n: stats.cutBodies }) + (stats.cutFailures ? ` ${t('({n} Schnitt-Fehler)', { n: stats.cutFailures })}` : ''),
      res.plan ? t('Grundriss {n} Elemente', { n: res.plan.items.length }) + (res.plan.projections.length ? t(' + Projektion') : '') : '',
      { mono: t('Server {a} ms · 3D {b} ms · Aufbau {c} ms', { a: tServer, b: ms(scene.ms), c: ms(stats.ms) }) },
      unsupported ? t('Befehl unbekannt, bitte nachpflegen: {list}', { list: unsupported }) : '',
      fileNote,
    ], Boolean(err || unsupported));
  } catch (e) {
    document.querySelector('.app')?.classList.remove('no-status');
    setStatus([t('Verbindung fehlgeschlagen: {e}', { e: String(e) })], true);
  } finally {
    if (no === requestNo) busy.hidden = true;
  }
}

// ---- configuration as link: ?cfg= holds the parameters that differ from the object's defaults

function configuration(): Record<string, unknown> {
  if (!defaults) return {};
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(values)) {
    if (JSON.stringify(v) !== JSON.stringify(defaults[k])) out[k] = v;
  }
  return out;
}

function encodeConfig(cfg: Record<string, unknown>): string {
  const bytes = new TextEncoder().encode(JSON.stringify(cfg));
  let bin = '';
  bytes.forEach(b => (bin += String.fromCharCode(b)));
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function decodeConfig(s: string | null): Record<string, unknown> | null {
  if (!s) return null;
  try {
    const bin = atob(s.replace(/-/g, '+').replace(/_/g, '/'));
    const cfg = JSON.parse(new TextDecoder().decode(Uint8Array.from(bin, c => c.charCodeAt(0))));
    return cfg && typeof cfg === 'object' && !Array.isArray(cfg) ? cfg : null;
  } catch {
    return null;
  }
}

/** Address of the current object and configuration (embedding parameters left out). */
function configLink(): string {
  const url = new URL(window.location.href);
  for (const k of ['embed', 'theme', 'cfg', 'src']) url.searchParams.delete(k);
  if (!url.searchParams.get('gsm')) url.searchParams.set('id', objectId);
  const cfg = configuration();
  if (Object.keys(cfg).length) url.searchParams.set('cfg', encodeConfig(cfg));
  return url.toString();
}

/** The standalone viewer keeps the address up to date, so it can be bookmarked or copied directly. */
function syncAddress(): void {
  if (embedded || devInfo) return;
  const url = new URL(window.location.href);
  const cfg = configuration();
  if (!url.searchParams.get('gsm')) url.searchParams.set('id', objectId);
  if (Object.keys(cfg).length) url.searchParams.set('cfg', encodeConfig(cfg));
  else url.searchParams.delete('cfg');
  if (url.toString() !== window.location.href) history.replaceState(null, '', url);
}

async function init(): Promise<void> {
  showVersion();
  initDesktopFolder();
  // names as in the CMS field may carry the file extension
  const devSrc = query.get('src');
  if (devSrc) {
    // VS Code shows the viewer in a webview, which does not open the manual (PDF) in a tab
    $('#manual-btn').hidden = true;
    devInfo = await fetchDev(devSrc);
    if (!devInfo) {
      status.textContent = t('Live-Vorschau: kein Objekt gefunden – liegt es in einem Quellordner des Vorschau-Servers?');
      status.classList.add('error');
      return;
    }
    setExtraParams({ src: devInfo.dir });
  }
  const gsmList = (query.get('gsm') ?? '').split(',').map(n => n.trim().replace(/\.gsm$/i, '')).filter(Boolean).join(',');
  const listFilter = { lib: query.get('lib') ?? undefined, ordner: query.get('ordner') ?? undefined, id: query.get('id') ?? undefined,
    gsm: gsmList.includes(',') || embedded ? gsmList || undefined : undefined };
  const [objects, cat] = await Promise.all([
    // one name selects an object, several names restrict the selection (embedded: always)
    listObjects(listFilter),
    fetchAttributes(),
  ]);
  catalogue = cat;
  if (!devSrc) void watchSync(objects, listFilter);
  document.querySelectorAll<HTMLButtonElement>('.rail-item').forEach(b => b.addEventListener('click', () => railClick(b.dataset.tab as Tab)));
  $('#panel-close').addEventListener('click', () => setPanelOpen(false));
  $('#panel-open').addEventListener('click', () => setPanelOpen(true));
  $('#theme-btn').addEventListener('click', toggleTheme);
  $('#undo').addEventListener('click', undo);
  $('#redo').addEventListener('click', redo);
  if (uiMode === 'schlicht') {
    // plain variant: tabs in the panel, a button for the panel, the hints in a drawer above the status bar
    document.querySelectorAll<HTMLButtonElement>('.panel-tabs button').forEach(b => b.addEventListener('click', () => setTab(b.dataset.tab as Tab)));
    $('#settings-toggle').addEventListener('click', () => setPanelOpen(!panelOpen(), false));
    const drawer = $('#hint-drawer');
    drawer.appendChild($('#tab-hin'));
    $('#tab-hin').hidden = false;
    $('#hint-link').addEventListener('click', () => { drawer.hidden = !drawer.hidden; });
  } else {
    $('#hint-link').addEventListener('click', () => railClick('hin'));
  }
  initKeys();
  showHistory();
  // embedded on a web page: no history, the embedding page chooses the theme
  if (embedded || uiMode !== 'voll') {
    $('#rail-ver').hidden = true;
    $('#theme-btn').hidden = true;
    document.querySelector('.app')?.classList.add('no-status'); // until a problem (or a hint) shows up
  }
  window.addEventListener('resize', () => showDialog());
  // panel open/closed (more room for 3D / floor plan, e.g. in a narrow VS Code pane): ?panel=0|1,
  // else the last choice in this browser; on narrow screens the panel lies over the view and starts closed
  let storedSide: string | null = null;
  try { storedSide = localStorage.getItem('gdlweb.sideHidden'); } catch { /* storage blocked */ }
  const panel = query.get('panel');
  const narrow = matchMedia('(max-width: 820px)').matches;
  // stacked (VS Code): the remembered choice of the three parts decides, not the panel rules
  if (stackMode) applyStack();
  else setPanelOpen(panel !== null ? panel !== '0' : narrow || uiMode === 'schlicht' ? false : storedSide !== '1', false);
  objectList = objects;
  fillObjectSelect(objects);
  objectSelect.addEventListener('change', () => {
    objectId = objectSelect.value;
    if (devInfo) {
      // live preview: the chosen object becomes the current one
      devInfo.dir = devInfo.dirs[objectId] ?? devInfo.dir;
      devInfo.id = objectId;
      setExtraParams({ src: devInfo.dir });
    }
    objectName = objects.find(o => o.id === objectId)?.name ?? objectId;
    values = {};
    pageOverride = null;
    clearHistory();
    rememberObject(objects);
    load().then(() => {
      startView();
      viewer.fit();
      planView.fit(); // a new object: the plan fits again, also after the user had zoomed
    });
  });
  $('#fit').addEventListener('click', fitView);
  $('#zoom-in').addEventListener('click', () => (activeView === '2d' ? planView.zoomBy(0.8) : viewer.zoomBy(0.8)));
  $('#zoom-out').addEventListener('click', () => (activeView === '2d' ? planView.zoomBy(1.25) : viewer.zoomBy(1.25)));
  document.querySelectorAll<HTMLButtonElement>('.views button').forEach(b => b.addEventListener('click', () => {
    if (stackMode) toggleStack(b.dataset.view as 'ui' | '3d' | '2d');
    else setView(b.dataset.view === '2d' ? '2d' : '3d');
  }));
  // dropping a moving hotspot in the floor plan sets its parameter (like Archicad's graphical editing)
  planView.onEdit = changes => changeParams(changes);
  planView.paramOrder = name => {
    const i = lastParams.findIndex(p => p.name.toUpperCase() === name.toUpperCase());
    return i < 0 ? Number.MAX_SAFE_INTEGER : i;
  };
  // the same in 3D: moving 3D hotspots are dragged along their line / arc around the axis
  viewer.onHotspotEdit = changes => changeParams(changes);
  // click on a body: its source line — status line, and in VS Code the editor jumps there
  const showSource = (what: string) => ([script, line]: [string, number]) => {
    status.textContent = t('{what} aus {script}, Zeile {line}', { what: t(what), script: scriptLabel(script), line });
    status.classList.remove('error');
    const host = vscodeHost();
    if (devInfo && host) window.parent.postMessage({ type: 'gdl-viewer:source', script, line }, host);
  };
  viewer.onPick = showSource('Körper');
  // the same in the floor plan: 2D elements and lines projected from 3D bodies (PROJECT2)
  planView.onPick = showSource('Element');
  viewer.paramOrder = planView.paramOrder;
  $<HTMLSelectElement>('#wall-preset').addEventListener('change', e => {
    wallPreset = (e.target as HTMLSelectElement).value;
    try {
      localStorage.setItem('gdlweb.wall', wallPreset);
    } catch {
      // private mode: the choice holds for this page only
    }
    void load();
  });
  for (const key of ['mirrored', 'rotated', 'flipped'] as const) {
    $<HTMLInputElement>(`#place-${key}`).addEventListener('change', e => {
      placement[key] = (e.target as HTMLInputElement).checked;
      void load();
    });
  }
  $<HTMLInputElement>('#place-elevation').addEventListener('change', e => {
    const input = e.target as HTMLInputElement;
    const v = Number(input.value.replace(',', '.'));
    // the server takes 0 … 10 m as well
    placement.elevation = Number.isFinite(v) ? Math.min(10, Math.max(0, v)) : 0;
    input.value = String(placement.elevation);
    void load();
  });
  $<HTMLInputElement>('#place-sill').addEventListener('change', e => {
    const input = e.target as HTMLInputElement;
    const raw = input.value.trim().replace(',', '.');
    const v = Number(raw);
    // empty: back to the object's AC_wido_sill; the server takes 0 … 2 m
    placement.sill = raw === '' || !Number.isFinite(v) ? null : Math.min(2, Math.max(0, v));
    input.value = placement.sill === null ? '' : String(placement.sill);
    void load();
  });
  $('#wall-toggle').addEventListener('click', () => toggleDisplay('wall'));
  $('#hotspots').addEventListener('click', () => toggleDisplay('hotspots'));
  $('#dims').addEventListener('click', () => toggleDisplay('dims'));
  $<HTMLInputElement>('#edges').addEventListener('change', e => viewer.setEdges((e.target as HTMLInputElement).checked));
  // language of the interface (i18n.ts); the desktop app follows with its menus (preload.js)
  const langSelect = $<HTMLSelectElement>('#lang-select');
  langSelect.value = lang;
  langSelect.addEventListener('change', () => {
    const l = langSelect.value === 'en' ? 'en' : 'de';
    (window as unknown as { gdlDesktop?: { setLanguage?: (l: string) => void } }).gdlDesktop?.setLanguage?.(l);
    setLang(l);
  });
  if (lang === 'en') $('#manual-btn').setAttribute('href', 'handbuch/GDL-Viewer_User_Manual_EN.pdf');
  // ?light=1: white background without grid (screenshots for the manual)
  if (query.get('light') === '1') viewer.setLightBackground(true);
  $('#reset').addEventListener('click', resetAll);

  const wanted = devInfo?.id ?? query.get('id') ?? '';
  const first = gsmList.split(',')[0].trim().toLowerCase();
  const start = objects.find(o => o.id === wanted) ?? (first ? objects.find(o => o.name.toLowerCase() === first) : undefined);
  if ((wanted || first) && !start) {
    status.textContent = t('Objekt „{name}“ ist nicht verfügbar.', { name: wanted || gsmList });
    status.classList.add('error');
    objectSelect.setAttribute('data-none', '');
    return;
  }
  objectId = (start ?? objects[0])?.id ?? '';
  if (!objectId) {
    const sync = await fetchSyncStatus();
    const desktop = Boolean((window as unknown as { gdlDesktop?: unknown }).gdlDesktop);
    status.textContent = sourceProblems.length
      ? t('Keine Objekte – {p}', { p: sourceProblems.join(' · ') })
      // desktop app: reading starts with the window (the progress may still be missing), then the main folder
      : sync?.running || (desktop && !sync?.available) || (!desktop && sync?.available)
      ? t('Noch keine Objekte – die Sammlungen werden eingelesen …')
      : desktop
      ? t('Keine Objekte im Hauptordner – Datei → Hauptordner wählen')
      : t('Keine Objekte – Sammlungen als Ordner in bibliothek/ ablegen oder Quellen in config.json eintragen (Handbuch Kapitel 03 und 08)');
    status.classList.add('error');
    return;
  }
  objectSelect.value = objectId;
  objectName = objects.find(o => o.id === objectId)?.name ?? objectId;
  initLighting();
  initSection();
  initExport();
  popup($<HTMLButtonElement>('#settings-btn'), $('#settings-panel'));
  popup($<HTMLButtonElement>('#place-btn'), $('#place-panel'));
  initFolderUpload(objects);
  await load();
  // configuration from the link: applied on top of the defaults, the parameter script follows it
  const cfg = decodeConfig(query.get('cfg'));
  if (cfg && Object.keys(cfg).length) {
    Object.assign(values, cfg);
    // the parameter script sees every name of the configuration (like a free hotspot, reference run 12)
    await load({ changed: Object.keys(cfg).join(',') });
  }
  startView();
  if (devSrc) watchSources(devSrc, objects);
  // nothing to show in the settings tab: open the parameter list instead
  if (!lastDialog) setTab('par');
  if (debugView && debugView !== 'plan') viewer.view(debugView);
}

/**
 * Stacked layout (in VS Code, or ?layout=stapel; ?layout=normal switches it off): the dialog on top, 3D in the
 * middle, the floor plan below — each one switchable in the toolbar, at least one stays; remembered here.
 */

function toggleStack(part: 'ui' | '3d' | '2d'): void {
  stack[part] = !stack[part];
  if (!stack.ui && !stack['3d'] && !stack['2d']) stack[part] = true; // one stays
  applyStack();
}

function applyStack(): void {
  try { localStorage.setItem('gdlweb.stack', JSON.stringify(stack)); } catch { /* storage blocked */ }
  const body = document.body;
  body.classList.add('stack');
  body.classList.toggle('panel-closed', !stack.ui);
  $('#panel-open').hidden = true;
  $('#panel-open-sep').hidden = true;
  body.classList.toggle('dialog-only', stack.ui && !stack['3d'] && !stack['2d']);
  body.classList.toggle('split', stack['3d'] && stack['2d']);
  $('#view3d').hidden = !stack['3d'];
  $('#planport').hidden = !stack['2d'];
  document.querySelectorAll<HTMLButtonElement>('.views button').forEach(x => {
    const on = stack[(x.dataset.view ?? '') as 'ui' | '3d' | '2d'] === true;
    x.classList.toggle('on', on);
    x.setAttribute('aria-pressed', String(on));
  });
  // zoom, fit and the 3D tools act on the 3D view when it is there
  activeView = stack['3d'] ? '3d' : '2d';
  $('#chip-view').textContent = [stack['3d'] ? '3D' : '', stack['2d'] ? t('Grundriss') : ''].filter(Boolean).join(' + ') || t('Dialog');
  $('#section-btn').closest('.menu')!.toggleAttribute('hidden', !stack['3d']);
  if (stack.ui) showDialog();
  // the panes change size: lay out again once the browser has applied it
  requestAnimationFrame(() => {
    if (stack['2d']) {
      showPlan();
      planView.fit();
    }
  });
}

function setView(v: '3d' | '2d'): void {
  activeView = v;
  document.querySelectorAll<HTMLButtonElement>('.views button').forEach(x => x.classList.toggle('on', x.dataset.view === v));
  $('#planport').hidden = v !== '2d';
  $('#chip-view').textContent = v === '2d' ? t('Grundriss') : t('3D-Ansicht');
  // the 3D tools (section, light, zoom of the camera) act on the 3D view only
  $('#section-btn').closest('.menu')!.toggleAttribute('hidden', v === '2d');
  showPlan();
}

function fitView(): void {
  if (activeView === '2d') {
    planView.fit();
    showPlan();
  } else viewer.fit();
}

/** Display stack: wall piece, hotspots, dimensions. */
function toggleDisplay(key: keyof typeof display): void {
  display[key] = !display[key];
  const btn = $({ wall: '#wall-toggle', hotspots: '#hotspots', dims: '#dims' }[key]);
  btn.classList.toggle('on', display[key]);
  btn.setAttribute('aria-pressed', String(display[key]));
  if (key === 'wall') viewer.setWallVisible(display.wall);
  if (key === 'hotspots') {
    viewer.setHotspots(lastHotspots, display.hotspots);
    planView.showHotspots = display.hotspots;
  }
  if (key === 'dims') viewer.setDimensions(display.dims ? dimensionSpec() : null);
  showPlan();
}

/** Dimensions: doors/windows A × B of the opening (above the sill height), else the bounding box. */
function dimensionSpec(): DimSpec {
  const num = (n: string) => {
    const p = lastParams.find(x => x.name.toUpperCase() === n);
    return typeof p?.value === 'number' ? p.value : null;
  };
  const [a, b, h] = [num('A'), num('B'), num('ZZYZX')];
  if (!$('#place-menu').hidden && a !== null && b !== null) return { kind: 'opening', a, b, z0: placement.elevation };
  return {
    kind: 'box',
    names: {
      ...(a !== null ? { x: { name: 'A', value: a } } : {}),
      ...(b !== null ? { y: { name: 'B', value: b } } : {}),
      ...(h !== null ? { z: { name: 'ZZYZX', value: h } } : {}),
    },
  };
}

/** Every changed parameter back to its default value — one step in the history. */
function resetAll(): void {
  record(Object.keys(configuration()));
  values = {};
  void load();
}

// ---- keyboard: not while typing in a field (except Esc)

function initKeys(): void {
  const dlg = $('#keys-dialog');
  const show = (open: boolean) => { dlg.hidden = !open; };
  $('#keys-btn').addEventListener('click', () => show(true));
  $('#keys-link').addEventListener('click', () => show(true));
  $('#keys-close').addEventListener('click', () => show(false));
  dlg.addEventListener('click', e => { if (e.target === dlg) show(false); });
  document.addEventListener('keydown', e => {
    const t = e.target as HTMLElement;
    const typing = t.matches('input:not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]), select, textarea') || t.isContentEditable;
    if (e.key === 'Escape') {
      if (!dlg.hidden) show(false);
      else if (typing) t.blur();
      return;
    }
    if (typing) return;
    const mod = e.ctrlKey || e.metaKey;
    if (mod && e.key.toLowerCase() === 'z') {
      e.preventDefault();
      if (e.shiftKey) redo(); else undo();
      return;
    }
    if (mod && e.key.toLowerCase() === 'y') {
      e.preventDefault();
      redo();
      return;
    }
    if (mod || e.altKey) return;
    const act: Record<string, () => void> = {
      '0': () => { if (stackMode) toggleStack('ui'); },
      '1': () => (stackMode ? toggleStack('3d') : setView('3d')),
      '2': () => (stackMode ? toggleStack('2d') : setView('2d')),
      f: fitView,
      w: () => { if (!$('#wall-toggle').hidden) toggleDisplay('wall'); },
      h: () => toggleDisplay('hotspots'),
      m: () => toggleDisplay('dims'),
      l: toggleShadows,
      t: () => { if (!embedded) toggleTheme(); },
      '/': () => {
        setTab('par');
        if (!panelOpen()) setPanelOpen(true);
        paramsHost.querySelector<HTMLInputElement>('input[type=search]')?.focus();
      },
      '?': () => show(true),
    };
    const f = act[e.key.toLowerCase()];
    if (f) {
      e.preventDefault();
      f();
    }
  });
}

/**
 * First view of an object from ?start= (auto: what the object actually draws). Runs again on
 * every object change. Settings only (no 3D/floor plan buttons) just when embedded — standalone
 * the views stay, so an object that fails to draw does not hide them for the next one.
 */
function startView(): void {
  if (stackMode) {
    applyStack();
    return;
  }
  const start = query.get('view') === 'plan' ? '2d' : (query.get('start') ?? 'auto');
  const has3d = lastBodies > 0;
  const has2d = (lastPlan?.items.length ?? 0) > 0 || (lastPlan?.projections.length ?? 0) > 0;
  const choice = start === 'auto' ? (has3d ? '3d' : has2d ? '2d' : embedded ? 'dialog' : '3d') : start;
  document.body.classList.toggle('dialog-only', choice === 'dialog');
  if (choice !== 'dialog') setView(choice === '2d' ? '2d' : '3d');
}

type Unknown = { view: string; cmd: string; n: number; at?: ScriptLine };

/** Commands (and command variants {n}) the viewer does not know yet, per view, with their first script line. */
function unknownCommands(res: ModelResponse): Unknown[] {
  const views: [string, { unsupported?: Record<string, number>; unsupportedAt?: Record<string, ScriptLine> } | null | undefined][] = [
    ['3D', res.scene], [t('Grundriss'), res.plan], [t('Dialog'), res.ui],
  ];
  return views.flatMap(([view, v]) => Object.entries(v?.unsupported ?? {}).map(([cmd, n]) => ({ view, cmd, n, at: v?.unsupportedAt?.[cmd] })));
}

/**
 * Live preview inside the VS Code extension (or any page that frames it): hand errors, warnings,
 * PRINT output and unknown commands with script and line to the embedding page, which shows them
 * at the source line. Only in the local live preview (devInfo) — the folders never leave this computer.
 */
function notifyHost(res: ModelResponse, unknown: Unknown[]): void {
  const host = vscodeHost();
  if (!devInfo || !host) return;
  const errors = [res.error, res.scene?.error, res.plan?.error, res.ui?.error].filter((e): e is NonNullable<typeof e> => Boolean(e));
  window.parent.postMessage({
    type: 'gdl-viewer:result',
    object: objectId,
    dir: devInfo.dir,
    dirs: devInfo.dirs,
    errors,
    warnings: res.messages?.warnings ?? [],
    prints: res.messages?.prints ?? [],
    unknown,
  }, host);
}

/**
 * Origin of the embedding page if it is a VS Code webview, else null. Messages with local folders
 * go only there — any other page that frames the local viewer gets nothing.
 */
function vscodeHost(): string | null {
  if (window.parent === window) return null;
  const parent = location.ancestorOrigins?.[0] ?? '';
  return parent.startsWith('vscode-webview://') ? parent : null;
}

/** Hints area: errors, warnings, unknown commands and PRINT output, each with script and line. */
type Hint = { sev: 'Fehler' | 'Warnung' | 'Info'; text: string; script: string; line?: number };
let hints: Hint[] = [];
let hintFilter: 'all' | 'warn' | 'info' = 'all';

function showMessages(res: ModelResponse, unknown: Unknown[]): void {
  const m = res.messages;
  // only where the sources are open (selfGDL, local live preview); never for closed objects or embedded
  const available = Boolean(m) && uiMode !== 'kompakt';
  $('#rail-hin').hidden = !available;
  const errors = [res.error, res.scene?.error, res.plan?.error, res.ui?.error].filter((e): e is NonNullable<typeof e> => Boolean(e));
  hints = available ? [
    ...errors.map(e => ({ sev: 'Fehler' as const, text: e.message, script: e.script, line: e.line })),
    ...unknown.map(u => ({ sev: 'Warnung' as const, text: t('Befehl unbekannt, bitte nachpflegen: {cmd} ({view}, {n}×)', { cmd: u.cmd, view: u.view, n: u.n }), script: u.at?.script ?? u.view, line: u.at?.line })),
    ...m!.warnings.map(w => ({ sev: 'Warnung' as const, text: w.message, script: w.script, line: w.line })),
    ...m!.prints.map(p => ({ sev: 'Info' as const, text: p.text, script: p.script, line: p.line })),
  ] : [];
  hintCounts = { warnings: hints.filter(h => h.sev !== 'Info').length, infos: hints.filter(h => h.sev === 'Info').length };
  const badge = $('#badge-hin');
  badge.hidden = hints.length === 0;
  badge.textContent = String(hints.length);
  const link = $('#hint-link');
  link.hidden = hints.length === 0;
  link.lastElementChild!.textContent = t('{n} Hinweise', { n: hints.length });
  if (uiMode === 'schlicht') {
    // the status bar only carries the hints (and problems): without them it disappears
    document.querySelector('.app')?.classList.toggle('no-status', hints.length === 0);
    if (!hints.length) $('#hint-drawer').hidden = true;
  }
  if (!available && activeTab === 'hin') setTab('ui');
  renderHints();
}

/** "3d" → "3D-Skript", "Makro x: 2d" → "Makro x, 2D-Skript"; views (3D, Grundriss, Dialog) stay. */
function scriptLabel(script: string): string {
  const names: Record<string, string> = { master: t('Master'), '2d': '2D', '3d': '3D', ui: t('Interface'), parameter: t('Parameter'), properties: t('Eigenschaften'), context: t('Kontext') };
  const m = script.match(/^Makro (.+?): (\w+)$/);
  if (m) return t('Makro {name}, {s}-Skript', { name: m[1], s: names[m[2]] ?? m[2] });
  return names[script] ? t('{s}-Skript', { s: names[script] }) : script;
}

function renderHints(): void {
  const host = $('#tab-hin');
  const bar = document.createElement('div');
  bar.className = 'bar';
  const seg = document.createElement('div');
  seg.className = 'seg-ctl';
  for (const [key, label] of [['all', t('Alle {n}', { n: hints.length })], ['warn', t('Warnungen {n}', { n: hintCounts.warnings })], ['info', t('Infos {n}', { n: hintCounts.infos })]] as const) {
    const b = Object.assign(document.createElement('button'), { type: 'button', textContent: label });
    b.classList.toggle('on', hintFilter === key);
    b.addEventListener('click', () => { hintFilter = key; renderHints(); });
    seg.appendChild(b);
  }
  bar.append(seg, Object.assign(document.createElement('span'), { className: 'grow' }),
    Object.assign(document.createElement('span'), { className: 'note', textContent: lastBuild ? t('Letzter Aufbau {time}', { time: lastBuild.toLocaleTimeString(locale) }) : '' }));
  const list = hints.filter(h => hintFilter === 'all' || (hintFilter === 'info') === (h.sev === 'Info'));
  const host2 = vscodeHost();
  const rows = list.map(h => {
    const row = document.createElement('div');
    row.className = `hint ${h.sev === 'Info' ? 'info' : 'warn'}`;
    const meta = document.createElement('div');
    meta.className = 'meta mono';
    meta.append(Object.assign(document.createElement('span'), { textContent: scriptLabel(h.script) }));
    if (h.line) meta.append(Object.assign(document.createElement('span'), { textContent: t('Zeile {n}', { n: h.line }) }));
    meta.append(Object.assign(document.createElement('span'), { className: 'sev', textContent: t(h.sev) }));
    const body = document.createElement('div');
    body.append(Object.assign(document.createElement('div'), { className: 'text', textContent: h.text }), meta);
    row.append(Object.assign(document.createElement('span'), { className: 'dot' }), body);
    // in VS Code a click opens the script at the line (like a click on a body)
    if (devInfo && host2 && h.line) {
      row.classList.add('link');
      row.addEventListener('click', () => window.parent.postMessage({ type: 'gdl-viewer:source', script: h.script, line: h.line }, host2));
    }
    return row;
  });
  host.replaceChildren(bar, ...(rows.length ? rows : [Object.assign(document.createElement('div'), { className: 'empty', textContent: t('Keine Hinweise.') })]));
  if (activeTab === 'hin') updatePanelTitle();
}

/** Download name: last path part, no hidden name, a text extension (else ".txt" is appended). */
function textFileName(name: string): string {
  const base = (name.split(/[:/\\]/).pop() ?? '').replace(/[^\p{L}\p{N} ._()[\]-]/gu, '_').replace(/^[. ]+/, '') || 'ausgabe';
  return /\.(txt|csv|tsv|dat|log|xml|json)$/i.test(base) ? base : `${base}.txt`;
}

/** Status bar note when the object wrote files (text add-on): they wait in the info area. */
let fileNote = '';

/** Objects of the selection (library title for the info area). */
let objectList: ObjectInfo[] = [];

/**
 * Info area: what the viewer knows about the object (no paths), the Archicad version it follows, and the
 * files the object wrote via the TEXT add-on — downloaded only on click (the old WebControl saved them unasked).
 */
function showInfo(res: ModelResponse): void {
  const files: OutputFile[] = res.files ?? [];
  const badge = $('#badge-info');
  badge.hidden = files.length === 0;
  badge.textContent = String(files.length);
  fileNote = files.length ? t('Dateien ({n}) zum Herunterladen unter Info', { n: files.length }) : '';
  const lib = objectList.find(o => o.id === objectId)?.libraryTitle ?? '';
  const names: Record<string, string> = { master: t('Master'), '2d': '2D', '3d': '3D', parameter: t('Parameter'), ui: t('Interface'), properties: t('Eigenschaften') };
  const rows: [string, string, boolean?][] = [
    ['Name', objectName, true],
    ...(lib ? [['Bibliothek', lib] as [string, string]] : []),
    ...(res.object?.subtype ? [['Subtyp', res.object.subtype] as [string, string]] : []),
    ['Archicad', t('gerechnet wie Archicad 27')],
    ...(res.object?.scripts.length ? [['Skripte', res.object.scripts.map(t => names[t] ?? t).join(' · ')] as [string, string]] : []),
  ];
  const dl = document.createElement('div');
  dl.className = 'info-list';
  for (const [k, v, mono] of rows) {
    dl.append(Object.assign(document.createElement('span'), { className: 'k', textContent: t(k) }), Object.assign(document.createElement('span'), { className: mono ? 'v mono' : 'v', textContent: v }));
  }
  const parts: HTMLElement[] = [dl];
  if (files.length) {
    const box = document.createElement('div');
    box.className = 'files';
    box.append(Object.assign(document.createElement('h3'), { textContent: t('Vom Objekt geschriebene Dateien') }),
      Object.assign(document.createElement('p'), { textContent: t('Das Objekt hat {what} über das Text-Add-on erzeugt. Sie werden nur gespeichert, wenn Sie sie hier herunterladen.', { what: files.length === 1 ? t('eine Datei') : t('{n} Dateien', { n: files.length }) }) }));
    for (const f of files) {
      const row = document.createElement('div');
      row.className = 'file';
      const label = document.createElement('span');
      label.append(Object.assign(document.createElement('span'), { className: 'mono', textContent: f.name }), ' ',
        Object.assign(document.createElement('small'), { textContent: `${f.size < 1024 ? `${f.size} Byte` : `${(f.size / 1024).toLocaleString(locale, { maximumFractionDigits: 1 })} KB`}${f.truncated ? t(', gekürzt') : ''}` }));
      const btn = Object.assign(document.createElement('button'), { type: 'button', className: 'btn sm', textContent: t('Herunterladen') });
      btn.addEventListener('click', () => {
        // plain text only, under a text name — never a script or program (the server checks this as
        // well: ModelService::safeFileName)
        const url = URL.createObjectURL(new Blob([f.content], { type: 'text/plain;charset=utf-8' }));
        const a = Object.assign(document.createElement('a'), { href: url, download: textFileName(f.name) });
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      });
      row.append(label, btn);
      box.appendChild(row);
    }
    parts.push(box);
  }
  const wrap = document.createElement('div');
  wrap.className = 'info';
  wrap.append(...parts, legalNotice());
  $('#tab-info').replaceChildren(wrap);
}

/**
 * Attribution and trademark notice (GRAPHISOFT-PUBLIC-PERMISSIONS.pdf, clauses 2.3 and 5) with the licence files and
 * the source code (AGPL-3.0, section 13). The attribution is Graphisoft's wording and stays English.
 */
function legalNotice(): HTMLElement {
  const box = document.createElement('div');
  box.className = 'legal';
  const p = (text: string) => Object.assign(document.createElement('p'), { textContent: text });
  const attribution = p('Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product.');
  attribution.lang = 'en';
  box.append(Object.assign(document.createElement('h3'), { textContent: t('Rechtliches') }), attribution,
    p(t('GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE.')));
  if (vscodeHost()) {
    // a page inside a VS Code webview cannot open files: the extension has its own command
    box.append(p(t('Lizenztexte: Befehl „GDL Viewer: Lizenzen und Graphisoft-Erlaubnis“ in der Befehlspalette.')));
    return box;
  }
  const links = document.createElement('p');
  const files: [string, string][] = [
    ['Graphisoft Public Permissions (PDF)', 'legal/GRAPHISOFT-PUBLIC-PERMISSIONS.pdf'],
    [t('Hinweise und Änderungen (NOTICE)'), 'legal/NOTICE.txt'],
    [t('Lizenz GNU AGPL-3.0'), 'legal/LICENSE.txt'],
    [t('Quelltext'), 'https://github.com/gdl-joe/gdlviewer'],
  ];
  files.forEach(([label, href], i) => {
    if (i) links.append(' · ');
    links.append(Object.assign(document.createElement('a'), { href, target: '_blank', rel: 'noopener', textContent: label }));
  });
  box.append(links);
  return box;
}

/** Info area before the first result (or without any object): the legal notice alone. */
function showLegalOnly(): void {
  const wrap = document.createElement('div');
  wrap.className = 'info';
  wrap.append(legalNotice());
  $('#tab-info').replaceChildren(wrap);
}
showLegalOnly();

/**
 * Local live preview: ask once a second which object to show and whether its project was saved;
 * recalculate on change (keeping the entered values), switch objects when another one was saved.
 */
function watchSources(src: string, objects: ObjectInfo[]): void {
  let running = false;
  setInterval(async () => {
    if (running || !devInfo || !busy.hidden) return;
    running = true;
    try {
      const info = await fetchDev(src, devInfo.dir);
      if (!info) return;
      if (info.dir !== devInfo.dir) {
        const projectChanged = info.project !== devInfo.project;
        devInfo = info;
        setExtraParams({ src: info.dir });
        objectId = info.id;
        values = {};
        pageOverride = null;
        if (projectChanged) {
          objects.splice(0, objects.length, ...await listObjects());
          fillObjectSelect(objects);
        }
        objectSelect.value = objectId;
        objectName = objects.find(o => o.id === objectId)?.name ?? objectId;
        await load();
        startView();
        viewer.fit();
      } else if (info.stamp !== devInfo.stamp) {
        devInfo = { ...info, dir: devInfo.dir, id: devInfo.id };
        await load();
      }
    } finally {
      running = false;
    }
  }, 1000);
}

/** Files the server needs from a chosen folder (sources, parameter lists, library pictures). */
const WANTED = /(^|\/)(\d-[A-Za-z0-9]+-Script\.gdl|Parameters\.xml|paramlist\.xml|libpartdata\.xml|ancestry\.xml|(?:scripts|scripte|skripte)\/\w+\.gdl)$|\.(png|jpe?g|gif)$/i;

/** Desktop app: a folder dragged onto the window becomes the main folder (the app asks first, desktop/main.js). */
function initFolderDrop(dropFolder: (f: File) => Promise<void>): void {
  const hint = document.createElement('div');
  hint.className = 'drop-folder';
  hint.hidden = true;
  hint.textContent = t('Ordner hier ablegen – er wird zum Hauptordner');
  document.body.append(hint);
  // dragenter/dragleave also fire for every child element: count them
  let depth = 0;
  const files = (e: DragEvent) => e.dataTransfer?.types.includes('Files') ?? false;
  window.addEventListener('dragenter', e => { if (files(e)) { depth++; hint.hidden = false; } });
  window.addEventListener('dragleave', e => { if (files(e) && --depth <= 0) { depth = 0; hint.hidden = true; } });
  window.addEventListener('dragover', e => {
    if (!files(e)) return;
    e.preventDefault();
    e.dataTransfer!.dropEffect = 'copy';
  });
  window.addEventListener('drop', e => {
    if (!files(e)) return;
    e.preventDefault();
    depth = 0;
    hint.hidden = true;
    const f = e.dataTransfer?.files[0];
    if (f) void dropFolder(f);
  });
}

/**
 * Desktop app (GDL Viewer, desktop/preload.js): the button chooses the main folder, like ⌘O. Set up before anything
 * is shown — a main folder without readable objects (e.g. only password protected GSM) must not take the button away,
 * else there is no way back but the menu (bug 2026-11-09).
 */
function initDesktopFolder(): void {
  const desktop = (window as unknown as { gdlDesktop?: { chooseFolder: () => Promise<void>; dropFolder?: (f: File) => Promise<void>; platform: string } }).gdlDesktop;
  if (!desktop) return;
  const btn = $('#open-folder');
  btn.hidden = false;
  btn.title = t('Hauptordner wählen ({key}O)', { key: desktop.platform === 'darwin' ? '⌘' : lang === 'de' ? 'Strg+' : 'Ctrl+' });
  btn.addEventListener('click', () => void desktop.chooseFolder());
  if (desktop.dropFolder) initFolderDrop(desktop.dropFolder);
  initConverterSetting();
}

/**
 * Desktop app, settings: which LP_XMLConverter reads GSM, LCF and .libpack — the one chosen, else the one of an
 * installed Archicad (desktop/main.js). Choosing or resetting reads the collections again and reloads the page.
 */
function initConverterSetting(): void {
  const desktop = (window as unknown as { gdlDesktop?: {
    converter?: () => Promise<{ configured: string | null; effective: string | null } | null>;
    chooseConverter?: () => Promise<void>; resetConverter?: () => Promise<void>;
  } }).gdlDesktop;
  if (!desktop?.converter || !desktop.chooseConverter || !desktop.resetConverter) return;
  const show = async () => {
    const s = await desktop.converter!();
    if (!s) return;
    const path = $('#conv-path');
    path.textContent = s.effective
      ? `${s.configured && s.configured === s.effective ? t('Gewählt') : t('Aus Archicad')}: ${s.effective}`
      : t('Keiner gefunden – GSM, LCF und .libpack lassen sich nicht öffnen. Kostenlos bei Graphisoft: github.com/GRAPHISOFT/archicad-api-devkit (Releases)');
    path.title = s.effective ?? '';
    $('#conv-reset').hidden = !s.configured;
    $('#conv-row').hidden = false;
  };
  $('#conv-choose').addEventListener('click', () => void desktop.chooseConverter!().then(show));
  $('#conv-reset').addEventListener('click', () => void desktop.resetConverter!().then(show));
  void show();
}

/** Version of the server (api.php?action=health) — the same number in the web viewer, the desktop app and VS Code. */
function showVersion(): void {
  void health.then(h => {
    if (typeof h?.version !== 'string') return;
    const el = $('#version');
    el.textContent = `v${h.version}`;
    el.title = `${h.name ?? 'GDL Viewer'} ${h.version}`;
    el.hidden = false;
  });
}

/** Standalone: open a folder (02_source or HSF); its objects are calculated on the server for an hour. */
function initFolderUpload(objects: ObjectInfo[]): void {
  const input = $<HTMLInputElement>('#folder-input');
  // desktop app: the button is set up by initDesktopFolder
  if ((window as unknown as { gdlDesktop?: unknown }).gdlDesktop) return;
  // only where the server allows it (resources/features.json)
  health.then(h => { $('#open-folder').hidden = !h?.features?.upload; });
  $('#open-folder').addEventListener('click', () => input.click());
  input.addEventListener('change', async () => {
    const chosen = [...(input.files ?? [])].filter(f => WANTED.test(f.webkitRelativePath) && !/(^|\/)\./.test(f.webkitRelativePath));
    input.value = '';
    if (!chosen.length) {
      status.textContent = t('Im gewählten Ordner sind keine GDL-Quellen (1-Master-Script.gdl … oder HSF scripts/ + paramlist.xml).');
      status.classList.add('error');
      return;
    }
    const total = chosen.reduce((n, f) => n + f.size, 0);
    if (total > 10_000_000 || chosen.length > 600) {
      status.textContent = t('Der Ordner ist zu groß (höchstens 10 MB und 600 Dateien).');
      status.classList.add('error');
      return;
    }
    busy.hidden = false;
    try {
      const files = await Promise.all(chosen.map(async f => ({ path: f.webkitRelativePath, data: await toBase64(f) })));
      const up = await uploadFolder(files);
      setExtraParams({ upload: up.token });
      objects.splice(0, objects.length, ...up.objects);
      fillObjectSelect(objects);
      objectSelect.removeAttribute('data-none');
      const first = up.objects.find(o => o.placeable) ?? up.objects[0];
      objectId = first.id;
      objectName = first.name;
      objectSelect.value = objectId;
      values = {};
      pageOverride = null;
      await load();
      startView();
      viewer.fit();
      status.textContent = `${t('{n} Objekt(e) aus dem Ordner geladen – die Dateien liegen eine Stunde auf dem Server und werden dann gelöscht.', { n: up.objects.length })}  ·  ${status.textContent}`;
    } catch (e) {
      status.textContent = t('Ordner konnte nicht geladen werden: {e}', { e: e instanceof Error ? e.message : String(e) });
      status.classList.add('error');
    } finally {
      busy.hidden = true;
    }
  });
}

function toBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const r = new FileReader();
    r.onload = () => resolve(String(r.result).replace(/^data:[^,]*,/, ''));
    r.onerror = () => reject(r.error);
    r.readAsDataURL(file);
  });
}

/** Header pop-ups: one open at a time, closed by a click elsewhere or Escape. */
function popup(button: HTMLButtonElement, panel: HTMLElement): void {
  const set = (open: boolean) => {
    panel.hidden = !open;
    button.setAttribute('aria-expanded', String(open));
  };
  button.addEventListener('click', () => {
    const open = panel.hidden;
    document.querySelectorAll<HTMLElement>('.popover').forEach(p => (p.hidden = true));
    set(open);
  });
  document.addEventListener('mousedown', e => {
    if (!panel.hidden && !panel.contains(e.target as Node) && e.target !== button) set(false);
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') set(false);
  });
}

/** Live sections: horizontal height and vertical position/direction, applied at once in the browser. */
function initSection(): void {
  popup($<HTMLButtonElement>('#section-btn'), $('#section-panel'));
  const s: SectionSettings = structuredClone(SECTION_DEFAULT);
  const input = (id: string) => $<HTMLInputElement>(id);
  const show = () => {
    const pct = (v: number) => `${Math.round(v * 100)} %`;
    (input('#sec-h').nextElementSibling as HTMLOutputElement).value = pct(s.horizontal.height);
    (input('#sec-v').nextElementSibling as HTMLOutputElement).value = pct(s.vertical.pos);
    (input('#sec-v-angle').nextElementSibling as HTMLOutputElement).value = `${s.vertical.angle}°`;
    input('#sec-h').value = String(s.horizontal.height);
    input('#sec-v').value = String(s.vertical.pos);
    $('#section-btn').classList.toggle('active', s.horizontal.on || s.vertical.on);
  };
  const apply = () => {
    viewer.setSection(s);
    show();
  };
  // moving a slider switches its section on
  input('#sec-h').addEventListener('input', e => { s.horizontal.height = Number((e.target as HTMLInputElement).value); s.horizontal.on = input('#sec-h-on').checked = true; apply(); });
  input('#sec-v').addEventListener('input', e => { s.vertical.pos = Number((e.target as HTMLInputElement).value); s.vertical.on = input('#sec-v-on').checked = true; apply(); });
  input('#sec-v-angle').addEventListener('input', e => { s.vertical.angle = Number((e.target as HTMLInputElement).value); s.vertical.on = input('#sec-v-on').checked = true; apply(); });
  input('#sec-h-on').addEventListener('change', e => { s.horizontal.on = (e.target as HTMLInputElement).checked; apply(); });
  input('#sec-v-on').addEventListener('change', e => { s.vertical.on = (e.target as HTMLInputElement).checked; apply(); });
  input('#sec-h-flip').addEventListener('change', e => { s.horizontal.flip = (e.target as HTMLInputElement).checked; apply(); });
  input('#sec-v-flip').addEventListener('change', e => { s.vertical.flip = (e.target as HTMLInputElement).checked; apply(); });
  // dragging the arrow in the 3D view moves the plane: keep the sliders in step
  viewer.onSectionDrag = d => {
    s.horizontal.height = d.horizontal.height;
    s.vertical.pos = d.vertical.pos;
    show();
  };
  $('#sec-off').addEventListener('click', () => {
    s.horizontal.on = s.vertical.on = false;
    input('#sec-h-on').checked = input('#sec-v-on').checked = false;
    apply();
  });
  show();
}

const LIGHT_KEY = 'gdlweb.lighting';

/** key L: shadows on/off (set by initLighting) */
let toggleShadows: () => void = () => {};

function initLighting(): void {
  popup($<HTMLButtonElement>('#lighting-btn'), $('#lighting-panel'));
  let current: Lighting = { ...LIGHT_PRESETS.archicad };
  try {
    const saved = JSON.parse(localStorage.getItem(LIGHT_KEY) ?? 'null');
    if (saved && typeof saved === 'object') current = { ...current, ...saved };
  } catch { /* storage unavailable: defaults */ }
  const ranges = ['azimuth', 'elevation', 'sun', 'ambient'] as const;
  const shadows = $<HTMLInputElement>('#lt-shadows');
  const reflections = $<HTMLInputElement>('#lt-reflections');
  const show = () => {
    shadows.checked = current.shadows;
    reflections.checked = current.reflections !== false;
    // the light button of the display stack is "on" while the sun casts shadows
    $('#lighting-btn').classList.toggle('on', current.shadows);
    for (const k of ranges) {
      const input = $<HTMLInputElement>(`#lt-${k}`);
      input.value = String(current[k]);
      (input.nextElementSibling as HTMLOutputElement).value = k === 'azimuth' || k === 'elevation' ? `${current[k]}°` : current[k].toFixed(1);
    }
  };
  const apply = () => {
    viewer.setLighting(current);
    show();
    try { localStorage.setItem(LIGHT_KEY, JSON.stringify(current)); } catch { /* ignore */ }
  };
  shadows.addEventListener('change', () => { current.shadows = shadows.checked; apply(); });
  reflections.addEventListener('change', () => { current.reflections = reflections.checked; apply(); });
  toggleShadows = () => { current.shadows = !current.shadows; apply(); };
  for (const k of ranges) {
    $<HTMLInputElement>(`#lt-${k}`).addEventListener('input', e => { current[k] = Number((e.target as HTMLInputElement).value); apply(); });
  }
  document.querySelectorAll<HTMLButtonElement>('[data-preset]').forEach(b => b.addEventListener('click', () => {
    current = { ...LIGHT_PRESETS[b.dataset.preset as keyof typeof LIGHT_PRESETS] };
    apply();
  }));
  apply();
}

function initExport(): void {
  const panel = $('#export-panel');
  popup($<HTMLButtonElement>('#export-btn'), panel);
  panel.querySelectorAll<HTMLButtonElement>('[data-export]').forEach(b => b.addEventListener('click', async () => {
    panel.hidden = true;
    const kind = b.dataset.export;
    try {
      if (kind?.startsWith('plan') && lastPlan) {
        // the plan may not have been drawn yet (3D view active): draw it once
        renderPlan(lastPlan);
        if (activeView !== '2d') planView.fit(); // fit again once the plan becomes visible
      }
      if (kind === 'link') {
        const link = configLink();
        try {
          await navigator.clipboard.writeText(link);
          status.textContent = t('Link zur Konfiguration kopiert ({n} geänderte Parameter)', { n: Object.keys(configuration()).length });
          status.classList.remove('error');
        } catch {
          window.prompt(t('Link zur Konfiguration:'), link); // clipboard blocked (e.g. in an iframe)
        }
        return;
      }
      if (kind === '3d-png') export3dPng(viewer, objectName);
      else if (kind === '3d-pdf') await export3dPdf(viewer, objectName);
      else if (kind === 'plan-png') await exportPlanPng(planView, objectName);
      else if (kind === 'plan-pdf') await exportPlanPdf(planView, objectName);
      else if (kind?.startsWith('model-')) await export3dModel(viewer, objectName, kind.slice(6) as ModelFormat);
    } catch (e) {
      status.textContent = t('Export fehlgeschlagen: {e}', { e: String(e instanceof Error ? e.message : e) });
      status.classList.add('error');
    }
  }));
}

/** Selection grouped by library; hidden when there is nothing to choose. */
/**
 * Desktop app: the collections are read in a process of their own (bin/sync-sources.php). While it runs a banner with
 * a spinner names the collection; when a round brought new or changed objects, the object choice follows — without
 * reloading (the shown object keeps its values). Nothing to watch on a web server (available = false).
 */
async function watchSync(objects: ObjectInfo[], filter: Parameters<typeof listObjects>[0]): Promise<void> {
  const banner = $('#sync-banner');
  const text = banner.querySelector('.txt') as HTMLElement;
  // desktop app: it starts reading right after opening the window — the progress may appear a moment later
  const desktop = Boolean((window as unknown as { gdlDesktop?: unknown }).gdlDesktop);
  let wasRunning = false;
  let seenAt = -1;
  let changedSoFar = 0;
  for (;;) {
    const s = await fetchSyncStatus();
    if (!s?.available && seenAt === -1) {
      if (!desktop) return;
      await new Promise(r => setTimeout(r, 1500));
      continue;
    }
    const running = Boolean(s?.running);
    banner.hidden = !running;
    if (running) text.textContent = t('Sammlungen werden eingelesen … {n} von {total} · {title}', { n: s?.n ?? 0, total: s?.total ?? 0, title: s?.title ?? '' });
    const roundEnded = !running && s?.at !== undefined && s.at !== seenAt && seenAt !== -1;
    // a collection was read while the others are still running: show its objects already
    const collectionDone = running && (s?.changed ?? 0) > changedSoFar;
    changedSoFar = running ? s?.changed ?? 0 : 0;
    if ((wasRunning && !running) || (roundEnded && (s?.changed ?? 0) > 0) || collectionDone) {
      if (!objects.length) {
        location.reload(); // there was nothing to show yet: start the viewer with the objects
        return;
      }
      const fresh = await listObjects(filter);
      objects.splice(0, objects.length, ...fresh);
      const current = objectSelect.value;
      fillObjectSelect(objects);
      if (objects.some(o => o.id === current)) objectSelect.value = current;
    }
    wasRunning = running;
    seenAt = s?.at ?? seenAt;
    await new Promise(r => setTimeout(r, running ? 1000 : 4000));
  }
}

function fillObjectSelect(objects: ObjectInfo[]): void {
  const groups = new Map<string, ObjectInfo[]>();
  for (const o of objects) {
    const key = o.libraryTitle ?? '';
    groups.set(key, [...(groups.get(key) ?? []), o]);
  }
  const option = (o: ObjectInfo) => {
    const opt = Object.assign(document.createElement('option'), { value: o.id, textContent: o.label ?? o.name });
    // for the tree view of the picker
    if (o.folder) opt.dataset.folder = o.folder;
    if (o.preview) opt.dataset.preview = '1';
    return opt;
  };
  objectSelect.replaceChildren(...[...groups].map(([title, list]) => {
    if (groups.size === 1 || !title) return list.map(option);
    const g = Object.assign(document.createElement('optgroup'), { label: title });
    g.append(...list.map(option));
    return [g];
  }).flat());
  // embedded with nothing to choose: no object field and no heading (the picker follows data-none); on its own the
  // viewer keeps showing the name of its only object
  const noChoice = objects.length < 2 && embedded;
  objectSelect.toggleAttribute('data-none', noChoice);
  $('.obj-label').hidden = noChoice;
}

/** Keep the address shareable: ?gsm= follows the selection (not in embedded mode). */
function rememberObject(objects: ObjectInfo[]): void {
  if (embedded) return;
  const o = objects.find(x => x.id === objectId);
  if (!o) return;
  const q = new URLSearchParams(location.search);
  q.delete('id');
  if (!(q.get('gsm') ?? '').includes(',')) q.set('gsm', o.name);
  history.replaceState(null, '', `${location.pathname}?${q}`);
}

// preview pictures (make-previews.mjs) and the GDL probe (gdl-probe.mjs): the object as a picture on white —
// 3D without grid, floor plan; without a view the one shown (objects without bodies start with the floor plan)
if (previewMode) {
  const w = window as unknown as {
    gdlPreview: (view?: '3d' | '2d', size?: number) => Promise<string>;
    gdlInfo: () => {
      bounds: { min: number[]; max: number[] } | null; status: string; view: string;
      problems: { sev: string; text: string; script?: string; line?: number }[];
    };
  };
  w.gdlPreview = async (view, size = 320) => {
    const v = view ?? activeView;
    if (v !== activeView) setView(v);
    return v === '2d' ? planPngUrl(planView, size) : viewer.snapshot(1, { white: true });
  };
  // problems: errors and warnings of the hints list (gdl-images.mjs names them next to the picture)
  w.gdlInfo = () => ({ bounds: viewer.bounds(), status: status.textContent ?? '', view: activeView, problems: hints.filter(h => h.sev !== 'Info') });
  // dialog pages for handbook pictures (gdl-images.mjs): list them, show one the way the page navigation does
  (window as unknown as { gdlDialog: unknown }).gdlDialog = {
    pages: () => (lastDialog ? Object.entries(lastDialog.pages).map(([id, p]) => ({ id: Number(id), title: p.title, parent: p.parent })) : []),
    show: async (page: number) => {
      setTab('ui');
      setPanelOpen(true, false);
      const d = lastDialog;
      const holder = d?.pageParam ? lastParams.find(x => x.name.toUpperCase() === d.pageParam!.toUpperCase()) : undefined;
      pageOverride = holder ? null : page;
      if (holder) {
        values[holder.name] = page;
        await load();
      }
      showDialog();
    },
  };
}

void init();
