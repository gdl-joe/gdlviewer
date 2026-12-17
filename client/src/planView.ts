// Floor-plan view (2D script) as SVG: object coordinates in metres, y up.
// Pan with the mouse, zoom with the wheel.

import { dragFree, editGroups, handles, type EditGroup } from './hotspotEdit';
import { CHECK_CURSOR, HOTSPOT_PINK } from './hotspotStyle';
import type { AttributeCatalogue, Plan, PlanGradient, PlanItem } from './types';
import { t } from './i18n';

const SVG = 'http://www.w3.org/2000/svg';

export interface ProjectionImage {
  url: string;
  /** model rectangle covered by the image */
  x0: number;
  y0: number;
  x1: number;
  y1: number;
}

/**
 * Screen/image: strokes in pixels (pixels per pen millimetre and per dash millimetre);
 * paper: everything in model metres for output at 1:scale.
 */
type Mode = { screen: true; strokePx: number; dashPx: number } | { screen: false; scale: number };

const SCREEN: Mode = { screen: true, strokePx: 4, dashPx: 1.6 };

interface Built {
  defs: SVGDefsElement;
  paths: SVGGElement;
  texts: SVGGElement;
  box: { x0: number; y0: number; x1: number; y1: number };
}

export class PlanView {
  private last: { plan: Plan; catalogue: AttributeCatalogue | null; projection: ProjectionImage | null } | null = null;

  private readonly svg: SVGSVGElement;
  private view = { x: 0, y: 0, w: 1, h: 1 };
  /** The user panned or zoomed: keep that view; otherwise the plan always fits (new object, values, size). */
  private moved = false;
  private lastBox: { x0: number; y0: number; x1: number; y1: number } | null = null;
  private drag: { x: number; y: number } | null = null;

  constructor(private readonly host: HTMLElement) {
    this.svg = document.createElementNS(SVG, 'svg');
    this.svg.classList.add('plan-svg');
    host.appendChild(this.svg);
    this.svg.addEventListener('wheel', e => this.zoom(e), { passive: false });
    // diamond handles keep their pixel size when the view is resized
    new ResizeObserver(() => {
      // a pane that changes size (panel, window, plan becoming visible) keeps the plan fitted
      if (!this.moved) this.fitBox();
      for (const kn of this.knobs) this.placeKnob(kn);
    }).observe(this.svg);
    this.svg.addEventListener('pointerdown', e => {
      this.drag = { x: e.clientX, y: e.clientY };
      this.press = { x: e.clientX, y: e.clientY, t: performance.now() };
      this.svg.setPointerCapture(e.pointerId);
    });
    this.svg.addEventListener('pointermove', e => {
      if (!this.drag) return;
      const k = this.view.w / this.svg.clientWidth;
      if (e.clientX !== this.drag.x || e.clientY !== this.drag.y) this.moved = true;
      this.view.x -= (e.clientX - this.drag.x) * k;
      this.view.y -= (e.clientY - this.drag.y) * k;
      this.drag = { x: e.clientX, y: e.clientY };
      this.applyView();
    });
    this.svg.addEventListener('pointerup', e => {
      this.drag = null;
      const p = this.press;
      this.press = null;
      // a click (no drag): the source of the drawn element under the pointer
      if (p && this.onPick && Math.hypot(e.clientX - p.x, e.clientY - p.y) <= 5 && performance.now() - p.t <= 500) {
        const src = this.pickAt(e.clientX, e.clientY);
        if (src) this.onPick(src);
      }
    });
  }

  /** Click on a drawn element: its source (script, line) — set only for open sources (ModelService). */
  onPick: ((src: [string, number]) => void) | null = null;
  private press: { x: number; y: number; t: number } | null = null;

  /** Topmost element with a source at the point or up to 4 px around it (lines are thin). */
  private pickAt(x: number, y: number): [string, number] | null {
    for (const r of [0, 2, 4]) {
      for (const [dx, dy] of r === 0 ? [[0, 0]] : [[r, 0], [-r, 0], [0, r], [0, -r], [r, r], [-r, -r], [r, -r], [-r, r]]) {
        for (const el of document.elementsFromPoint(x + dx, y + dy)) {
          if (!this.svg.contains(el)) continue;
          const s = (el as SVGElement).dataset?.src;
          if (s) {
            const [script, line] = s.split('\n');
            return [script, Number(line)];
          }
        }
      }
    }
    return null;
  }

  render(plan: Plan, catalogue: AttributeCatalogue | null, projection: ProjectionImage | null): void {
    this.last = { plan, catalogue, projection };
    const { defs, paths, texts, box } = build(plan, catalogue, projection, SCREEN);
    this.svg.replaceChildren(defs, paths, texts, this.hotspotLayer(plan));
    this.lastBox = Number.isFinite(box.x0) ? box : null;
    if (!this.moved) this.fitBox();
    this.applyView();
  }

  /** Fit the last drawn plan into the pane — not while the pane has no size yet (hidden behind the 3D view). */
  private fitBox(): void {
    const box = this.lastBox;
    const r = this.host.getBoundingClientRect();
    if (!box || r.width < 2 || r.height < 2) return;
    const pad = Math.max(box.x1 - box.x0, box.y1 - box.y0) * 0.08 + 0.05;
    this.fitTo(box.x0 - pad, -box.y1 - pad, box.x1 - box.x0 + 2 * pad, box.y1 - box.y0 + 2 * pad);
    this.applyView();
  }

  /**
   * The last rendered plan for output at 1:scale: SVG in millimetres on paper, pen widths
   * and line type dashes in paper millimetres (not screen pixels).
   */
  exportSvg(scale: number, marginMm = 10, image?: { longSidePx: number }): { svg: SVGSVGElement; widthMm: number; heightMm: number } | null {
    if (!this.last) return null;
    const { plan, catalogue, projection } = this.last;
    // image: pixel strokes like on screen, a bit heavier for the higher resolution
    const mode: Mode = image ? { screen: true, strokePx: 6, dashPx: 4 } : { screen: false, scale };
    const { defs, paths, texts, box } = build(plan, catalogue, projection, mode);
    if (!Number.isFinite(box.x0)) return null;
    const k = 1000 / scale; // model metres → paper millimetres
    const widthMm = (box.x1 - box.x0) * k + 2 * marginMm;
    const heightMm = (box.y1 - box.y0) * k + 2 * marginMm;
    const svg = document.createElementNS(SVG, 'svg');
    svg.setAttribute('xmlns', SVG);
    const px = image ? image.longSidePx / Math.max(widthMm, heightMm) : 0;
    svg.setAttribute('width', image ? String(Math.round(widthMm * px)) : `${widthMm}mm`);
    svg.setAttribute('height', image ? String(Math.round(heightMm * px)) : `${heightMm}mm`);
    svg.setAttribute('viewBox', `0 0 ${widthMm} ${heightMm}`);
    const g = document.createElementNS(SVG, 'g');
    g.setAttribute('transform', `translate(${marginMm - box.x0 * k},${marginMm + box.y1 * k}) scale(${k})`);
    g.append(paths, texts);
    svg.append(defs, g);
    return { svg, widthMm, heightMm };
  }

  /** Show HOTSPOT2 points (screen only, never exported). */
  showHotspots = false;

  /** Graphical editing: called with the parameter and its new value when a moving hotspot is dropped. */
  onEdit: ((changes: { ref: { name: string; idx: number[] }; value: number }[]) => void) | null = null;

  /** Position of a parameter in the parameter list (coincident hotspots: higher one wins). */
  paramOrder: (name: string) => number = () => 0;

  /** Moving hotspots: drawn in screen pixels, rescaled on every zoom (applyView). */
  private knobs: { el: SVGPathElement; x: number; y: number }[] = [];

  private placeKnob(kn: { el: SVGPathElement; x: number; y: number }): void {
    const k = this.view.w / (this.svg.clientWidth || 1);
    kn.el.setAttribute('transform', `translate(${kn.x},${-kn.y}) scale(${k})`);
  }

  private hotspotLayer(plan: Plan): SVGGElement {
    const g = document.createElementNS(SVG, 'g');
    this.knobs = [];
    if (!this.showHotspots) return g;
    const groups = editGroups(plan.hotspots ?? []);
    const moving = new Set(groups.map(x => x.moving));
    for (const h of plan.hotspots ?? []) {
      if (h.hidden || moving.has(h)) continue;
      // zero-length path with round caps: a fixed-size dot at any zoom
      const d = document.createElementNS(SVG, 'path');
      d.setAttribute('d', `M ${h.p[0]} ${-h.p[1]} l 0 0`);
      d.setAttribute('stroke', '#14161c');
      d.setAttribute('stroke-width', '7');
      d.setAttribute('stroke-linecap', 'round');
      d.setAttribute('vector-effect', 'non-scaling-stroke');
      if (h.param) d.appendChild(Object.assign(document.createElementNS(SVG, 'title'), { textContent: h.param }));
      g.appendChild(d);
    }
    for (const set of handles(groups, this.paramOrder)) g.appendChild(this.handle(set, plan.scale));
    return g;
  }

  /**
   * Draggable moving hotspot: follows its constraint (line or arc) — or, for two coincident length
   * groups, moves freely and edits both — and sets the parameter(s) on release.
   */
  private handle(set: EditGroup[], scale: number): SVGGElement {
    const grp = set[0];
    const wrap = document.createElementNS(SVG, 'g');
    const guide = document.createElementNS(SVG, 'line');
    for (const [k, v] of Object.entries({ stroke: HOTSPOT_PINK, 'stroke-width': '1', 'stroke-dasharray': '4 3', 'vector-effect': 'non-scaling-stroke', visibility: 'hidden' })) guide.setAttribute(k, v);
    // diamond as in Archicad; a free pair (two coincident groups) as a disc
    const knob = document.createElementNS(SVG, 'path');
    knob.setAttribute('d', set.length > 1 ? 'M -6.5 0 A 6.5 6.5 0 1 0 6.5 0 A 6.5 6.5 0 1 0 -6.5 0 Z' : 'M 0 -7 L 7 0 L 0 7 L -7 0 Z');
    knob.setAttribute('fill', HOTSPOT_PINK);
    const kn = { el: knob, x: grp.moving.p[0], y: grp.moving.p[1] };
    this.knobs.push(kn);
    const place = (x: number, y: number) => { kn.x = x; kn.y = y; this.placeKnob(kn); };
    knob.style.cursor = CHECK_CURSOR;
    const names = set.map(g => `${g.param}${g.idx.length ? `[${g.idx.join('][')}]` : ''}`);
    const tip = document.createElementNS(SVG, 'title');
    tip.textContent = t('{names} – ziehen zum Ändern', { names: names.join(' + ') });
    knob.appendChild(tip);
    const label = document.createElementNS(SVG, 'text');
    for (const [k, v] of Object.entries({ fill: HOTSPOT_PINK, 'font-size': '12', 'font-family': 'system-ui, sans-serif', visibility: 'hidden' })) label.setAttribute(k, v);
    const fmt = (g: EditGroup, v: number) => `${v.toFixed(g.kind === 'angle' ? 2 : 3).replace('.', ',')}${g.kind === 'angle' ? '°' : g.paper ? ' mm' : ''}`;

    knob.addEventListener('pointerdown', e => {
      e.stopPropagation(); // no panning
      this.moved = true; // editing by hotspot: the plan must not jump under the pointer when it is recalculated
      knob.setPointerCapture(e.pointerId);
      guide.setAttribute('visibility', 'visible');
      label.setAttribute('visibility', 'visible');
      let values: number[] = [];
      const move = (ev: PointerEvent) => {
        const m = this.toModel(ev.clientX, ev.clientY);
        const r = dragFree(set, m[0], m[1], scale);
        values = r.values;
        place(r.p[0], r.p[1]);
        const from = set.length > 1 ? grp.moving.p : grp.kind === 'length' ? grp.base.p : grp.anchor.p;
        guide.setAttribute('x1', String(from[0])); guide.setAttribute('y1', String(-from[1]));
        guide.setAttribute('x2', String(r.p[0])); guide.setAttribute('y2', String(-r.p[1]));
        // label in screen pixels next to the pointer (unscaled text)
        const k = this.view.w / (this.svg.clientWidth || 1);
        label.setAttribute('transform', `translate(${r.p[0] + 10 * k},${-r.p[1] - 10 * k}) scale(${k})`);
        label.textContent = set.map((g, i) => `${names[i]} = ${fmt(g, values[i])}`).join('   ');
      };
      const up = () => {
        knob.removeEventListener('pointermove', move);
        knob.removeEventListener('pointerup', up);
        guide.setAttribute('visibility', 'hidden');
        label.setAttribute('visibility', 'hidden');
        if (values.length && values.every(Number.isFinite) && this.onEdit) {
          this.onEdit(set.map((g, i) => ({ ref: { name: g.param, idx: g.idx }, value: values[i] })));
        }
      };
      knob.addEventListener('pointermove', move);
      knob.addEventListener('pointerup', up);
    });
    wrap.append(guide, knob, label);
    return wrap;
  }

  /** Screen position → model coordinates (y up). */
  private toModel(clientX: number, clientY: number): [number, number] {
    const pt = this.svg.createSVGPoint();
    pt.x = clientX;
    pt.y = clientY;
    const m = this.svg.getScreenCTM();
    const p = m ? pt.matrixTransform(m.inverse()) : pt;
    return [p.x, -p.y];
  }

  fit(): void {
    this.moved = false;
    this.fitBox();
  }

  /** Zoom about the centre (buttons + / −): factor < 1 enlarges. */
  zoomBy(f: number): void {
    this.moved = true;
    const cx = this.view.x + this.view.w / 2;
    const cy = this.view.y + this.view.h / 2;
    this.view = { x: cx - (this.view.w * f) / 2, y: cy - (this.view.h * f) / 2, w: this.view.w * f, h: this.view.h * f };
    this.applyView();
  }

  private zoom(e: WheelEvent): void {
    e.preventDefault();
    this.moved = true;
    const f = Math.exp(e.deltaY * 0.0015);
    const r = this.svg.getBoundingClientRect();
    const mx = this.view.x + ((e.clientX - r.left) / r.width) * this.view.w;
    const my = this.view.y + ((e.clientY - r.top) / r.height) * this.view.h;
    this.view = { x: mx - (mx - this.view.x) * f, y: my - (my - this.view.y) * f, w: this.view.w * f, h: this.view.h * f };
    this.applyView();
  }

  private fitTo(x: number, y: number, w: number, h: number): void {
    const r = this.host.getBoundingClientRect();
    const aspect = (r.width || 1) / (r.height || 1);
    if (w / h > aspect) {
      const nh = w / aspect;
      this.view = { x, y: y - (nh - h) / 2, w, h: nh };
    } else {
      const nw = h * aspect;
      this.view = { x: x - (nw - w) / 2, y, w: nw, h };
    }
  }

  private applyView(): void {
    this.svg.setAttribute('viewBox', `${this.view.x} ${this.view.y} ${this.view.w} ${this.view.h}`);
    for (const kn of this.knobs) this.placeKnob(kn);
  }
}


/** Address of an object image (PICTURE2), set by the app. */
let planImageUrl: ((name: string) => string) | null = null;
export function setPlanImageUrl(fn: (name: string) => string): void {
  planImageUrl = fn;
}

function build(plan: Plan, project: AttributeCatalogue | null, projection: ProjectionImage | null, mode: Mode): Built {
  // line types defined in the script come with the plan, the project's with the catalogue
  const catalogue: AttributeCatalogue | null = plan.lineTypes?.length
    ? { ...(project ?? { materials: [], buildingMaterials: [], pens: [], fills: [], lineTypes: [], profiles: [] }), lineTypes: [...plan.lineTypes, ...(project?.lineTypes ?? [])] }
    : project;
  const paths = document.createElementNS(SVG, 'g');
  paths.setAttribute('transform', 'scale(1,-1)'); // model y up → SVG y down
  const defs = document.createElementNS(SVG, 'defs');
  const patterns = new Map<string, string>();
  const box = { x0: Infinity, y0: Infinity, x1: -Infinity, y1: -Infinity };
  const grow = (x: number, y: number) => {
    box.x0 = Math.min(box.x0, x); box.y0 = Math.min(box.y0, y);
    box.x1 = Math.max(box.x1, x); box.y1 = Math.max(box.y1, y);
  };

  if (projection) {
    const img = document.createElementNS(SVG, 'image');
    img.setAttribute('href', projection.url);
    img.setAttribute('x', String(projection.x0));
    img.setAttribute('y', String(-projection.y1));
    img.setAttribute('width', String(projection.x1 - projection.x0));
    img.setAttribute('height', String(projection.y1 - projection.y0));
    img.setAttribute('transform', 'scale(1,-1)');
    img.setAttribute('preserveAspectRatio', 'none');
    paths.appendChild(img);
    grow(projection.x0, projection.y0);
    grow(projection.x1, projection.y1);
  }

  const texts = document.createElementNS(SVG, 'g'); // drawn unmirrored on top
  for (const it of plan.items) {
    if (it.t === 'path') {
      paths.appendChild(withSrc(pathElement(it, catalogue, defs, patterns, mode), it.src));
      for (const [x, y] of it.pts) grow(x, y);
    } else if (it.t === 'image') {
      // unit square of the image (v downwards) → p0 + u·(pa − p0) + (1 − v)·(pb − p0), inside the y-up group
      const ax = it.pa[0] - it.p0[0], ay = it.pa[1] - it.p0[1], bx = it.pb[0] - it.p0[0], by = it.pb[1] - it.p0[1];
      const img = document.createElementNS(SVG, 'image');
      img.setAttribute('href', planImageUrl ? planImageUrl(it.image) : '');
      img.setAttribute('width', '1');
      img.setAttribute('height', '1');
      img.setAttribute('preserveAspectRatio', 'none');
      img.setAttribute('transform', `matrix(${ax},${ay},${-bx},${-by},${it.p0[0] + bx},${it.p0[1] + by})`);
      paths.appendChild(withSrc(img, it.src));
      for (const [x, y] of [it.p0, it.pa, it.pb, [it.pa[0] + bx, it.pa[1] + by]]) grow(x, y);
    } else {
      texts.appendChild(withSrc(textElement(it), it.src));
      for (const [x, y] of textCorners(it)) grow(x, y);
    }
  }
  return { defs, paths, texts, box };
}

/** Script and line on the SVG element, read back by a click (PlanView.pickAt). */
function withSrc<T extends SVGElement>(el: T, src: [string, number] | undefined): T {
  if (src) el.dataset.src = `${src[0]}\n${src[1]}`;
  return el;
}

function pathElement(it: Extract<PlanItem, { t: 'path' }>, catalogue: AttributeCatalogue | null, defs: SVGDefsElement, patterns: Map<string, string>, mode: Mode): SVGElement {
  let el: SVGElement;
  if (it.loops) {
    el = document.createElementNS(SVG, 'path');
    el.setAttribute('d', it.loops.map(l => `M${l.map(([x, y]) => `${x},${y}`).join('L')}Z`).join(''));
    el.setAttribute('fill-rule', 'evenodd');
  } else {
    el = document.createElementNS(SVG, it.closed ? 'polygon' : 'polyline');
    el.setAttribute('points', it.pts.map(([x, y]) => `${x},${y}`).join(' '));
  }
  if (it.fill) {
    const g = it.fill.gradient;
    const key = g
      ? `g|${JSON.stringify(g)}|${it.fill.color}|${it.fill.background ?? ''}`
      : `${it.fill.pattern}|${it.fill.color}|${it.fill.background ?? ''}|${it.fill.transform?.join(',') ?? ''}`;
    let id = patterns.get(key);
    if (!id && (g || it.fill.pattern)) {
      id = `${mode.screen ? 'fp' : 'xp'}${patterns.size}`;
      patterns.set(key, id);
      defs.appendChild(g
        ? fillGradient(id, g, it.fill.color, it.fill.background)
        : fillPattern(id, it.fill.pattern!, it.fill.color, it.fill.background, it.fill.transform ?? undefined));
    }
    el.setAttribute('fill', id ? `url(#${id})` : (it.fill.background ?? 'none'));
  } else {
    el.setAttribute('fill', 'none');
  }
  if (it.stroke) {
    el.setAttribute('stroke', it.stroke.color);
    el.setAttribute('stroke-linejoin', 'round');
    // pen width is millimetres on paper
    const unitPerMm = mode.screen ? mode.dashPx : mode.scale / 1000;
    if (mode.screen) {
      // as screen pixels, never thinner than 1 px
      el.setAttribute('stroke-width', String(Math.max(1, it.stroke.width * mode.strokePx)));
      el.setAttribute('vector-effect', 'non-scaling-stroke');
    } else {
      el.setAttribute('stroke-width', String(Math.max(it.stroke.width, 0.1) * unitPerMm));
    }
    const dash = dashArray(catalogue, it.stroke.lineType, unitPerMm);
    if (dash) el.setAttribute('stroke-dasharray', dash);
  }
  return el;
}

/**
 * Linear or radial gradient fill (Archicad LINEAR_ / RADIAL_GRADIENT_FILL): fill colour up to the start,
 * background at the end — with background pen 0 (POLY2_B …) it fades out. The inner radius becomes a stop instead
 * of the SVG 2 attribute fr, so every browser draws it alike.
 */
function fillGradient(id: string, g: PlanGradient, color: string, background: string | null): SVGGradientElement {
  const el = document.createElementNS(SVG, g.t === 'linear' ? 'linearGradient' : 'radialGradient');
  el.id = id;
  el.setAttribute('gradientUnits', 'userSpaceOnUse');
  if (g.t === 'linear') {
    for (const k of ['x1', 'y1', 'x2', 'y2'] as const) el.setAttribute(k, String(g[k]));
  } else {
    el.setAttribute('cx', String(g.cx));
    el.setAttribute('cy', String(g.cy));
    el.setAttribute('r', String(g.r));
  }
  const stop = (offset: number, c: string, opacity = 1) => {
    const s = document.createElementNS(SVG, 'stop');
    s.setAttribute('offset', String(offset));
    s.setAttribute('stop-color', c);
    if (opacity < 1) s.setAttribute('stop-opacity', String(opacity));
    el.appendChild(s);
  };
  stop(0, color);
  if (g.t === 'radial' && g.fr > 0) stop(Math.min(1, g.fr / g.r), color);
  if (background) stop(1, background);
  else stop(1, color, 0);
  return el;
}

function fillPattern(id: string, bits: string, color: string, background: string | null, transform?: number[]): SVGPatternElement {
  const p = document.createElementNS(SVG, 'pattern');
  p.id = id;
  p.setAttribute('patternUnits', 'userSpaceOnUse');
  // local origin / direction / distortion of the fill (POLY2_B{2}…): pattern metres → plan
  if (transform && transform.length === 6) p.setAttribute('patternTransform', `matrix(${transform.join(' ')})`);
  const tile = 0.04; // 8×8 bitmap tile size in metres
  p.setAttribute('width', String(tile));
  p.setAttribute('height', String(tile));
  if (background) {
    const bg = document.createElementNS(SVG, 'rect');
    bg.setAttribute('width', String(tile));
    bg.setAttribute('height', String(tile));
    bg.setAttribute('fill', background);
    p.appendChild(bg);
  }
  const cell = tile / 8;
  for (let row = 0; row < 8; row++) {
    const byte = parseInt(bits.substr(row * 2, 2), 16);
    for (let col = 0; col < 8; col++) {
      if (byte & (0x80 >> col)) {
        const r = document.createElementNS(SVG, 'rect');
        r.setAttribute('x', String(col * cell));
        r.setAttribute('y', String(row * cell));
        r.setAttribute('width', String(cell));
        r.setAttribute('height', String(cell));
        r.setAttribute('fill', color);
        p.appendChild(r);
      }
    }
  }
  return p;
}

let measureCtx: CanvasRenderingContext2D | null = null;

/**
 * Corners of a text in model coordinates (y up) — for fitting the view and the export frame; a plan of
 * only texts (selfgdl_STRSUB) would otherwise shrink to the insertion point. Width measured in the
 * browser font, height = font size; anchor and angle as in textElement.
 */
function textCorners(it: Extract<PlanItem, { t: 'text' }>): [number, number][] {
  measureCtx ??= document.createElement('canvas').getContext('2d');
  let w = it.text.length * it.size * 0.6;
  if (measureCtx) {
    // measured at 100 px and scaled: tiny model sizes (0.0025 m) round badly in canvas fonts
    measureCtx.font = `${it.face & 2 ? 'italic ' : ''}${it.face & 1 ? 'bold ' : ''}100px ${it.font}, Arial, sans-serif`;
    w = (measureCtx.measureText(it.text).width / 100) * it.size;
  }
  const h = it.size;
  const col = (it.anchor - 1) % 3;
  const row = Math.floor((it.anchor - 1) / 3);
  const x0 = col === 0 ? 0 : col === 1 ? -w / 2 : -w;
  // row 0 hangs below the point, row 2 stands on it (y up)
  const y0 = row === 0 ? -h : row === 1 ? -h / 2 : 0;
  const a = (it.angle * Math.PI) / 180;
  const c = Math.cos(a), sn = Math.sin(a);
  return [[x0, y0], [x0 + w, y0], [x0 + w, y0 + h], [x0, y0 + h]]
    .map(([u, v]) => [it.x + u * c - v * sn, it.y + u * sn + v * c] as [number, number]);
}

function textElement(it: Extract<PlanItem, { t: 'text' }>): SVGTextElement {
  const t = document.createElementNS(SVG, 'text');
  t.textContent = it.text;
  t.setAttribute('font-family', `${it.font}, Arial, sans-serif`);
  t.setAttribute('font-size', String(it.size));
  t.setAttribute('fill', it.color);
  if (it.face & 1) t.setAttribute('font-weight', 'bold');
  if (it.face & 2) t.setAttribute('font-style', 'italic');
  if (it.face & 4) t.setAttribute('text-decoration', 'underline');
  // anchor 1…9: 1 top-left, 2 top-centre, 3 top-right … 7 bottom-left, 8 bottom-centre, 9 bottom-right
  const col = (it.anchor - 1) % 3;
  const row = Math.floor((it.anchor - 1) / 3);
  t.setAttribute('text-anchor', ['start', 'middle', 'end'][col] ?? 'start');
  t.setAttribute('dominant-baseline', ['text-before-edge', 'central', 'text-after-edge'][row] ?? 'alphabetic');
  t.setAttribute('transform', `translate(${it.x},${-it.y}) rotate(${-it.angle})`);
  return t;
}

/** Dash pattern from a line type definition (paper mm), in units of $unitPerMm per millimetre. */
function dashArray(catalogue: AttributeCatalogue | null, idx: number, unitPerMm: number): string | null {
  const lt = catalogue?.lineTypes.find(l => l.idx === idx);
  if (!lt || lt.kind !== 'DashedLine' || !(lt.period > 0)) return null;
  const marks = lt.items
    .map(it => (it.t === 'dash' ? [it.b ?? 0, Math.max(it.l ?? 0, 0.3)] : it.t === 'dot' ? [it.x ?? 0, 0.3] : null))
    .filter((v): v is number[] => v !== null)
    .sort((a, b) => a[0] - b[0]);
  if (!marks.length) return null;
  // SVG dash arrays alternate dash, gap, dash, gap … starting with a dash
  const out: number[] = [];
  let pos = 0;
  for (const [b, l] of marks) {
    const gap = Math.max(b - pos, 0);
    if (out.length === 0) {
      if (gap > 0) out.push(0, gap);
    } else {
      out.push(gap);
    }
    out.push(l);
    pos = b + l;
  }
  out.push(Math.max(lt.period - pos, 0.01));
  return out.map(v => +(v * unitPerMm).toFixed(5)).join(' ');
}
