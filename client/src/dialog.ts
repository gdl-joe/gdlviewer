// Rebuild of the Archicad settings dialog from the Interface-script model (Etappe 5).
// Coordinates are Archicad pixels; elements of page 0 appear on every page.

import { picker } from './picker';
import { fillBackground, lineTypePreview, profilePreview, rgb, surfaceBackground } from './swatches';
import type { AttributeCatalogue, Dialog, DialogElement, Param, ParamRef } from './types';
import { locale, t } from './i18n';

export interface DialogCallbacks {
  /** value of a parameter (or of one array element) changed */
  change(ref: ParamRef, value: number | string): void;
  /** UI_BUTTON UI_FUNCTION pressed */
  button(id: number): void;
  /** several parameters at once (UI_COLORPICKER: red, green, blue) */
  changeMany(changes: { ref: ParamRef; value: number }[]): void;
  /** UI_BUTTON / UI_PICT_BUTTON UI_NEXT or UI_PREV pressed: the next (1) or previous (−1) page */
  page?(step: 1 | -1): void;
}

interface Ctx {
  params: Map<string, Param>;
  catalogue: AttributeCatalogue | null;
  imageUrl: (name: string) => string;
  cb: DialogCallbacks;
}

// UI_STYLE size: 0 small, 1 extra small, 2 large — measured in Archicad 27 (macOS, 2026-10-09, door library
// screenshots against Chrome text widths, all six texts within 1 px): 11 / 9 / 11 px (large = small), bold = 700,
// extra small is never italic ("Reduzierte Abfrage …" with UI_STYLE 1,2 appears upright)
const FONT_SIZES = [11, 9, 11];

export function renderDialog(
  host: HTMLElement,
  dialog: Dialog,
  page: number,
  params: Param[],
  catalogue: AttributeCatalogue | null,
  imageUrl: (name: string) => string,
  cb: DialogCallbacks,
): void {
  const ctx: Ctx = { params: new Map(params.map(p => [p.name.toUpperCase(), p])), catalogue, imageUrl, cb };
  const box = document.createElement('div');
  box.className = 'gdl-dialog';
  box.style.width = `${dialog.width}px`;
  box.style.height = `${dialog.height}px`;
  for (const e of dialog.elements) {
    if (e.page !== 0 && e.page !== page) continue;
    const node = renderElement(e, ctx, dialog);
    if (!node) continue;
    if (e.tooltip) node.title = e.tooltip;
    box.appendChild(node);
  }
  host.replaceChildren(box);
  // scale to the available width (never enlarge)
  const scale = Math.min(1, (host.clientWidth - 2) / dialog.width);
  box.style.transform = `scale(${scale})`;
  host.style.height = `${dialog.height * scale + 2}px`;
}

function place(el: HTMLElement, x: number, y: number, w?: number, h?: number): HTMLElement {
  el.style.left = `${x}px`;
  el.style.top = `${y}px`;
  if (w) el.style.width = `${w}px`;
  if (h) el.style.height = `${h}px`;
  return el;
}

function applyStyle(el: HTMLElement, style?: { size: number; face: number }): void {
  if (!style) return;
  el.style.fontSize = `${FONT_SIZES[style.size] ?? 11}px`;
  if (style.face & 1) el.style.fontWeight = '700';
  if (style.face & 2 && style.size !== 1) el.style.fontStyle = 'italic';
  if (style.face & 4) el.style.textDecoration = 'underline';
}

function renderElement(e: DialogElement, ctx: Ctx, dialog: Dialog): HTMLElement | null {
  switch (e.type) {
    case 'out': {
      const d = place(document.createElement('div'), e.x, e.y, e.w || undefined, e.h || undefined);
      d.className = 'ui-out';
      // Archicad breaks the line at "\n" in the text and wraps when the field is higher than one line
      // ("Holz-Umfassungszarge mit Holztürblatt" in 137 × 30: two lines, 13 px apart — measured)
      const text = e.text.replace(/\\n/g, '\n');
      d.textContent = text;
      if (text.includes('\n') || (e.h ?? 0) >= 26) d.classList.add('multi');
      d.style.textAlign = ['left', 'right', 'center'][e.align & 3] ?? 'left';
      applyStyle(d, e.style);
      return d;
    }
    case 'sep': {
      const d = document.createElement('div');
      d.className = 'ui-sep';
      const x = Math.min(e.x1, e.x2), y = Math.min(e.y1, e.y2);
      const w = Math.abs(e.x2 - e.x1), h = Math.abs(e.y2 - e.y1);
      place(d, x, y, Math.max(w, 1), Math.max(h, 1));
      if (w > 1 && h > 1) d.classList.add('rect');
      return d;
    }
    case 'group': {
      const d = place(document.createElement('div'), e.x, e.y, e.w, e.h);
      d.className = 'ui-group';
      d.appendChild(Object.assign(document.createElement('span'), { textContent: e.text }));
      return d;
    }
    case 'pict': {
      if (e.picture === '' || e.picture === null) return null;
      const img = place(document.createElement('img'), e.x, e.y, e.w || undefined, e.h || undefined) as HTMLImageElement;
      img.className = 'ui-pict';
      img.alt = '';
      img.src = ctx.imageUrl(String(e.picture));
      img.onerror = () => img.classList.add('missing');
      return img;
    }
    case 'button': {
      const b = place(document.createElement('button'), e.x, e.y, e.w, e.h) as HTMLButtonElement;
      b.type = 'button';
      b.className = 'ui-button';
      b.textContent = e.text;
      if (e.picture !== undefined && e.picture !== '') {
        // UI_PICT_BUTTON: the picture in its original size, the text is not shown
        b.textContent = '';
        b.classList.add('pict');
        b.appendChild(pictImage(e.picture, ctx));
      }
      applyStyle(b, e.style);
      if (e.kind === 'UI_FUNCTION' && e.id !== null) {
        b.addEventListener('click', () => ctx.cb.button(e.id as number));
        // common pattern: negative ids switch pages (gs_ui_current_page = -id)
        if (e.id < 0 && -e.id === dialog.currentPage) b.classList.add('active');
      } else if (e.kind === 'UI_LINK' && e.url) {
        b.addEventListener('click', () => window.open(e.url as string, '_blank', 'noopener'));
      } else if ((e.kind === 'UI_NEXT' || e.kind === 'UI_PREV') && ctx.cb.page) {
        // turn the page as Archicad does (KEUCO colorboards: own arrow buttons, page number in between)
        const step = e.kind === 'UI_NEXT' ? 1 : -1;
        b.addEventListener('click', () => ctx.cb.page?.(step));
      } else {
        b.disabled = true;
      }
      return b;
    }
    case 'textstyle':
      return textStyleField(e, ctx);
    case 'radio': {
      const p = ctx.params.get(e.param.name.toUpperCase());
      if (e.picture !== undefined) {
        // UI_PICT_RADIOBUTTON: a toggle showing the picture (or the text without picture)
        const b = place(document.createElement('button'), e.x, e.y, e.w, e.h) as HTMLButtonElement;
        b.type = 'button';
        b.className = 'ui-button pict';
        if (p && sameValue(valueOf(p, e.param), e.value)) b.classList.add('active');
        b.disabled = !p || p.locked;
        if (e.picture !== '') b.appendChild(pictImage(e.picture, ctx));
        else b.textContent = e.text;
        b.addEventListener('click', () => ctx.cb.change(e.param, e.value as number | string));
        applyStyle(b, e.style);
        return b;
      }
      const l = place(document.createElement('label'), e.x, e.y, e.w, e.h);
      l.className = 'ui-radio';
      const r = Object.assign(document.createElement('input'), { type: 'radio', checked: p ? sameValue(valueOf(p, e.param), e.value) : false });
      r.disabled = !p || p.locked;
      r.addEventListener('change', () => ctx.cb.change(e.param, e.value as number | string));
      l.append(r, document.createTextNode(e.text));
      applyStyle(l, e.style);
      return l;
    }
    case 'in':
      return infield(e, ctx);
    case 'list':
      return listField(e, ctx);
    case 'popup':
      return customPopup(e, ctx);
    case 'color':
      return colorPicker(e, ctx);
    case 'slider':
      return slider(e, ctx);
    case 'pushcheck': {
      const p = ctx.params.get(e.param.name.toUpperCase());
      const b = place(document.createElement('button'), e.x, e.y, e.w, e.h) as HTMLButtonElement;
      b.type = 'button';
      b.className = `ui-button pict${e.frame ? '' : ' frameless'}`;
      const on = p ? Number(valueOf(p, e.param)) !== 0 : false;
      if (on) b.classList.add('active');
      b.setAttribute('aria-pressed', String(on));
      b.disabled = !p || p.locked;
      if (e.picture !== '' && e.picture !== 0) b.appendChild(pictImage(e.picture, ctx));
      else b.textContent = e.text;
      b.addEventListener('click', () => ctx.cb.change(e.param, on ? 0 : 1));
      applyStyle(b, e.style);
      return b;
    }
  }
  return null;
}

/** UI_COLORPICKER: colour swatch; the browser's colour dialog writes red, green, blue (0 … 1). */
function colorPicker(e: Extract<DialogElement, { type: 'color' }>, ctx: Ctx): HTMLElement {
  const ps = e.params.map(r => ctx.params.get(r.name.toUpperCase()));
  const rgb01 = e.params.map((r, i) => Math.min(1, Math.max(0, Number(ps[i] ? valueOf(ps[i]!, r) : 0) || 0)));
  const hex = '#' + rgb01.map(v => Math.round(v * 255).toString(16).padStart(2, '0')).join('');
  const input = place(Object.assign(document.createElement('input'), { type: 'color', value: hex }), e.x, e.y, e.w, e.h) as HTMLInputElement;
  input.className = 'ui-color';
  input.disabled = ps.some(p => !p || p.locked);
  input.addEventListener('change', () => {
    const v = input.value.match(/[0-9a-f]{2}/gi)?.map(h => Math.round(parseInt(h, 16) / 255 * 1000) / 1000) ?? [];
    ctx.cb.changeMany(e.params.map((ref, i) => ({ ref, value: v[i] ?? 0 })));
  });
  return input;
}

/** UI_SLIDER: range input between the parameter's limits (VALUES … RANGE), integer steps. */
function slider(e: Extract<DialogElement, { type: 'slider' }>, ctx: Ctx): HTMLElement {
  const p = ctx.params.get(e.param.name.toUpperCase());
  const range = p?.options?.ranges?.[0];
  const listed = (p?.options?.values ?? []).filter((v): v is number => typeof v === 'number');
  // without RANGE: the integer limits Archicad uses (selfGDL)
  const lo = range?.lo ?? (listed.length ? Math.min(...listed) : -32768);
  const hi = range?.hi ?? (listed.length ? Math.max(...listed) : 32768);
  const input = place(Object.assign(document.createElement('input'), { type: 'range', min: String(lo), max: String(hi), step: '1' }), e.x, e.y, e.w, e.h) as HTMLInputElement;
  input.className = 'ui-slider';
  input.value = String(p ? Number(valueOf(p, e.param)) || 0 : 0);
  if (e.h > e.w) input.style.writingMode = 'vertical-lr';
  input.disabled = !p || p.locked;
  input.addEventListener('change', () => ctx.cb.change(e.param, Number(input.value)));
  return input;
}

function pictImage(picture: string | number, ctx: Ctx): HTMLImageElement {
  const img = Object.assign(document.createElement('img'), { alt: '' });
  img.src = ctx.imageUrl(String(picture));
  img.onerror = () => img.remove();
  return img;
}

/** UI_LISTFIELD: scrollable rows [icon] description | value field of the parameter. */
function listField(e: Extract<DialogElement, { type: 'list' }>, ctx: Ctx): HTMLElement {
  const box = place(document.createElement('div'), e.x, e.y, e.w, e.h);
  box.className = 'ui-list';
  if (e.headers[0] || e.headers[1]) {
    const head = document.createElement('div');
    head.className = 'ui-list-row head';
    head.append(Object.assign(document.createElement('span'), { textContent: e.headers[0] }), Object.assign(document.createElement('span'), { textContent: e.headers[1] }));
    box.appendChild(head);
  }
  for (const it of e.items) {
    const p = ctx.params.get(it.param.name.toUpperCase());
    const row = document.createElement('div');
    row.className = `ui-list-row${it.child ? ' child' : ''}`;
    const label = document.createElement('span');
    if (e.icons && it.picture !== '') label.appendChild(pictImage(it.picture, ctx));
    label.append(it.text || p?.description || it.param.name);
    row.appendChild(label);
    if (!it.param.name) {
      row.classList.add('group'); // no parameter: bold group line
    } else if (it.popup) {
      const field = customPopup({ type: 'popup', param: it.param, x: 0, y: 0, w: 0, h: 0, page: 0, ...it.popup }, ctx);
      field.style.position = 'static';
      row.appendChild(field);
    } else {
      const field = infield({ type: 'in', variant: 2, param: it.param, x: 0, y: 0, w: 0, h: 0, style: { size: 0, face: 0 }, page: 0 }, ctx);
      field.style.position = 'static';
      row.appendChild(field);
    }
    box.appendChild(row);
  }
  return box;
}

/** UI_CUSTOM_POPUP_INFIELD: tree of options; the first path levels become option groups. */
function customPopup(e: Extract<DialogElement, { type: 'popup' }>, ctx: Ctx): HTMLElement {
  const p = ctx.params.get(e.param.name.toUpperCase());
  const wrap = place(document.createElement('div'), e.x, e.y, e.w || undefined, e.h || undefined);
  wrap.className = 'ui-in';
  const sel = document.createElement('select');
  sel.disabled = !p || p.locked;
  const value = p ? valueOf(p, e.param) : undefined;
  const groups = new Map<string, HTMLOptGroupElement>();
  let lastGroup = '';
  let found = false;
  e.options.forEach((o, i) => {
    const opt = Object.assign(document.createElement('option'), { value: String(i), textContent: o.path[o.path.length - 1] ?? '' });
    if (!found && sameValue(o.value, value)) {
      opt.selected = true;
      found = true;
    }
    const group = o.path.slice(0, -1).join(' › ');
    if (!group) {
      sel.appendChild(opt);
      return;
    }
    // grouping 2: groups of the same name are shown once; 1: in the given order
    let g = e.grouping === 2 ? groups.get(group) : (group === lastGroup ? groups.get(group) : undefined);
    if (!g) {
      g = Object.assign(document.createElement('optgroup'), { label: group });
      groups.set(group, g);
      sel.appendChild(g);
    }
    lastGroup = group;
    g.appendChild(opt);
  });
  if (!found) {
    sel.prepend(Object.assign(document.createElement('option'), { value: '', textContent: e.shown || String(value ?? ''), selected: true }));
  }
  sel.addEventListener('change', () => {
    const o = e.options[Number(sel.value)];
    if (o) ctx.cb.change(e.param, o.value);
  });
  wrap.appendChild(sel);
  return wrap;
}

function valueOf(p: Param, ref: ParamRef): unknown {
  let v: unknown = p.value;
  for (const i of ref.idx) {
    v = v && typeof v === 'object' ? (v as Record<string, unknown>)[String(i)] : undefined;
  }
  return v;
}

function sameValue(a: unknown, b: unknown): boolean {
  if (typeof a === 'number' && typeof b === 'number') return Math.abs(a - b) < 1e-9;
  return String(a) === String(b);
}

const nf = new Intl.NumberFormat(locale, { maximumFractionDigits: 4, useGrouping: false });

// Archicad shows lengths with the working unit's decimals (m, 3 decimals: "0,040")
const fixed = (digits: number) => new Intl.NumberFormat(locale, { minimumFractionDigits: digits, maximumFractionDigits: digits, useGrouping: false });
const lengthFormat = fixed(3);
const angleFormat = fixed(2);

export function formatNumber(type: string, v: number): string {
  if (type === 'Length') return lengthFormat.format(v);
  if (type === 'Angle') return angleFormat.format(v);
  if (type === 'Integer') return String(Math.round(v));
  return nf.format(v);
}

export function parseNumber(s: string): number {
  return Number(s.trim().replace(/\s/g, '').replace(',', '.'));
}


function infield(e: Extract<DialogElement, { type: 'in' }>, ctx: Ctx): HTMLElement {
  const p = ctx.params.get(e.param.name.toUpperCase());
  const wrap = place(document.createElement('div'), e.x, e.y, e.w || undefined, e.h || undefined);
  wrap.className = 'ui-in';
  if (!p) {
    wrap.classList.add('unknown');
    wrap.textContent = e.param.name;
    return wrap;
  }
  const value = valueOf(p, e.param);
  const locked = p.locked;
  const send = (v: number | string) => ctx.cb.change(e.param, v);

  // value lists with texts/pictures (UI_INFIELD{2}/{3} or VALUES-backed); selfGDL UI_INFIELD{3} methods:
  // 1 catalogue, 2 picture popup with text, 3/9 picture popup, 4 picture radio buttons,
  // 5 text buttons, 6 picture buttons, 7 checkbox, 8 text popup
  if (e.items && e.items.length) {
    const items = e.items.map((it, i) => ({
      value: it.value ?? p.options?.values[i] ?? i + 1,
      text: it.text || String(it.value ?? ''),
      picture: it.picture,
    }));
    const method = e.method ?? 8;
    const pictureOf = (it: (typeof items)[number]) => cellPicture(e, it.picture, ctx);
    if (method === 7 && p.type === 'Boolean') {
      return fixedHeight(checkbox(wrap, Number(value) !== 0, items[1]?.text ?? '', locked, on => send(on ? 1 : 0)), e.h);
    }
    if (method === 4 || method === 5 || method === 6) {
      wrap.classList.add('ui-segments');
      for (const it of items) {
        const b = Object.assign(document.createElement('button'), { type: 'button', title: it.text });
        if (method === 5) b.textContent = it.text;
        else b.appendChild(pictureOf(it));
        b.className = sameValue(value, it.value) ? 'on' : '';
        b.disabled = locked;
        b.addEventListener('click', () => send(it.value as number | string));
        wrap.appendChild(b);
      }
      return wrap;
    }
    if (method === 1) {
      wrap.classList.add('ui-catalogue');
      for (const it of items) wrap.appendChild(catalogueCell(e, it, sameValue(value, it.value), pictureOf(it), locked, () => send(it.value as number | string)));
      return wrap;
    }
    if (method === 2 || method === 3 || method === 9) {
      const current = items.find(it => sameValue(value, it.value));
      const b = Object.assign(document.createElement('button'), { type: 'button', title: current?.text ?? String(value ?? '') });
      b.className = `ui-picpopup m${method}`;
      b.disabled = locked;
      if (current) b.appendChild(pictureOf(current));
      // the text only where the field has room beside the picture (Archicad: 27 px fields show picture and arrow only)
      if (method === 2 && current && e.w - (e.image?.[0] || e.cell?.[0] || 0) - 14 >= 24) {
        b.appendChild(Object.assign(document.createElement('span'), { className: 'label', textContent: current.text }));
      }
      b.appendChild(Object.assign(document.createElement('span'), { className: 'arrow', textContent: '›' }));
      b.addEventListener('click', () => openPopover(b, items.map(it => catalogueCell(e, it, sameValue(value, it.value), pictureOf(it), locked, () => send(it.value as number | string)))));
      wrap.appendChild(b);
      return wrap;
    }
    return fixedHeight(select(wrap, items.map(it => ({ value: it.value as number | string, text: it.text })), value, locked, send), e.h);
  }

  // attribute pickers like Archicad: previews + name in a searchable popup
  const cat = ctx.catalogue;
  const attrPicker = attributePicker(p.type, value, locked, send, cat);
  if (attrPicker) {
    wrap.appendChild(attrPicker);
    return wrap;
  }
  switch (p.type) {
    case 'Boolean':
      return fixedHeight(checkbox(wrap, Number(value) !== 0, '', locked, on => send(on ? 1 : 0)), e.h);
  }

  const opts = p.options;
  if (opts && opts.values.length && !opts.ranges.length && !opts.custom) {
    return fixedHeight(select(wrap, opts.values.map((v, i) => ({ value: v, text: opts.descriptions?.[i] ?? String(v) })), value, locked, send), e.h);
  }
  const inp = document.createElement('input');
  inp.type = 'text';
  inp.disabled = locked;
  const numeric = p.type !== 'String';
  inp.value = numeric && typeof value === 'number' ? formatNumber(p.type, value) : String(value ?? '');
  if (numeric) inp.inputMode = 'decimal';
  inp.addEventListener('change', () => {
    if (!numeric) return send(inp.value);
    const n = parseNumber(inp.value);
    if (Number.isFinite(n)) send(n);
    else inp.value = typeof value === 'number' ? formatNumber(p.type, value) : '';
  });
  wrap.appendChild(inp);
  // value list that also allows own entries (VALUES … CUSTOM): text field plus list button, like Archicad
  if (opts && opts.values.length && opts.custom) {
    const b = Object.assign(document.createElement('button'), { type: 'button', className: 'ui-listbtn', textContent: '›', disabled: locked });
    b.addEventListener('click', () => openPopover(b, opts.values.map((v, i) => {
      const row = Object.assign(document.createElement('button'), { type: 'button', className: 'ui-listrow', textContent: opts.descriptions?.[i] ?? String(v) });
      if (sameValue(v, value)) row.classList.add('on');
      row.addEventListener('click', () => send(v));
      return row;
    })));
    wrap.appendChild(b);
  }
  return fixedHeight(wrap, e.h);
}

/**
 * Picker for attribute parameters (surface, building material, pen, fill, line type) with previews,
 * shared by the settings dialog and the parameter list; null for other types.
 */
export function attributePicker(type: string, value: unknown, locked: boolean, send: (v: number) => void, cat: AttributeCatalogue | null): HTMLElement | null {
  switch (type) {
    case 'Material':
      return picker((cat?.materials ?? []).map(m => ({ value: m.idx, name: m.name, previews: [surfaceBackground(m.color, m.texture)] })), value, locked, send, t('Oberflächen'));
    case 'BuildingMaterial':
      return picker((cat?.buildingMaterials ?? []).map(b => ({
        value: b.idx, name: b.name, id: b.id, tooltip: t('Oberfläche: {s}', { s: b.surface }),
        previews: [fillBackground(b.fill), surfaceBackground(b.color, b.texture)],
      })), value, locked, send, t('Baustoffe'));
    case 'PenColor':
      return picker((cat?.pens ?? []).map(pn => ({ value: pn.idx, name: `${pn.idx}  (${pn.width.toLocaleString(locale)} mm)`, previews: [rgb(pn.color)] })), value, locked, send, t('Stifte'));
    case 'FillPattern':
      return picker((cat?.fills ?? []).map(f => ({ value: f.idx, name: f.name, previews: [fillBackground(f.pattern)] })), value, locked, send, t('Schraffuren'));
    case 'LineType':
      return picker((cat?.lineTypes ?? []).map(l => ({ value: l.idx, name: l.name, previews: [() => lineTypePreview(l, 64, 14)] })), value, locked, send, t('Linientypen'));
    case 'Profile':
      return picker((cat?.profiles ?? []).map(pr => ({ value: pr.idx, name: pr.name, previews: [() => profilePreview(pr)] })), value, locked, send, t('Profile'));
  }
  return null;
}

/**
 * Text, number and popup fields have a fixed height in Archicad (selfGDL UI_INFIELD: "in der Höhe
 * unveränderlich", depends on the font size); the script's height only counts for picture fields.
 */
const FIELD_H = 17;
function fixedHeight(wrap: HTMLElement, h: number): HTMLElement {
  wrap.style.height = `${Math.min(h || FIELD_H, FIELD_H)}px`;
  return wrap;
}

/** One picture of a catalogue: a cell of the common picture (images × rows) or the item's own picture. */
function cellPicture(e: Extract<DialogElement, { type: 'in' }>, picture: string | number, ctx: Ctx): HTMLElement {
  const [w, h] = e.image && e.image[0] > 0 ? e.image : [e.w || 32, e.h || 32];
  const d = document.createElement('div');
  d.className = 'ui-cellpic';
  d.style.width = `${w}px`;
  d.style.height = `${h}px`;
  if (e.picture !== undefined && e.picture !== '' && e.picture !== null) {
    const [n, rows] = e.strip ?? [1, 1];
    const cols = Math.max(1, Math.ceil(n / Math.max(1, rows)));
    const k = Math.max(0, Number(picture) - 1);
    const col = k % cols, row = Math.floor(k / cols);
    d.style.backgroundImage = `url("${ctx.imageUrl(String(e.picture))}")`;
    d.style.backgroundSize = `${cols * 100}% ${rows * 100}%`;
    d.style.backgroundPosition = `${cols > 1 ? (col / (cols - 1)) * 100 : 0}% ${rows > 1 ? (row / (rows - 1)) * 100 : 0}%`;
  } else if (picture !== '' && picture !== null && picture !== undefined) {
    d.style.backgroundImage = `url("${ctx.imageUrl(String(picture))}")`;
    d.style.backgroundSize = 'contain';
    d.style.backgroundPosition = 'center';
  }
  return d;
}

function catalogueCell(e: Extract<DialogElement, { type: 'in' }>, it: { text: string }, on: boolean, pic: HTMLElement, locked: boolean, pick: () => void): HTMLElement {
  const c = Object.assign(document.createElement('button'), { type: 'button', title: it.text, disabled: locked });
  c.className = `ui-cell${on ? ' on' : ''}`;
  if (e.cell && e.cell[0] > 0) {
    c.style.width = `${e.cell[0]}px`;
    c.style.minHeight = `${e.cell[1]}px`;
  }
  c.appendChild(pic);
  if (it.text) c.appendChild(Object.assign(document.createElement('span'), { textContent: it.text }));
  c.addEventListener('click', pick);
  return c;
}

/** Popup list below an anchor (fixed position, closes on the next click elsewhere). */
function openPopover(anchor: HTMLElement, children: HTMLElement[]): void {
  document.querySelector('.ui-popover')?.remove();
  const pop = document.createElement('div');
  pop.className = 'ui-popover';
  pop.append(...children);
  document.body.appendChild(pop);
  const r = anchor.getBoundingClientRect();
  const pw = pop.offsetWidth, ph = pop.offsetHeight;
  pop.style.left = `${Math.max(4, Math.min(r.left, window.innerWidth - pw - 4))}px`;
  pop.style.top = `${r.bottom + ph + 4 > window.innerHeight ? Math.max(4, r.top - ph - 2) : r.bottom + 2}px`;
  const close = (ev: Event) => {
    if (ev.type === 'keydown' && (ev as KeyboardEvent).key !== 'Escape') return;
    if (ev.type === 'pointerdown' && pop.contains(ev.target as Node)) return;
    pop.remove();
    document.removeEventListener('pointerdown', close, true);
    document.removeEventListener('keydown', close, true);
  };
  setTimeout(() => {
    document.addEventListener('pointerdown', close, true);
    document.addEventListener('keydown', close, true);
  });
  pop.addEventListener('click', ev => { if ((ev.target as HTMLElement).closest('button')) pop.remove(); });
}

function checkbox(wrap: HTMLElement, checked: boolean, text: string, locked: boolean, on: (v: boolean) => void): HTMLElement {
  const l = document.createElement('label');
  l.className = 'ui-check';
  const cb = Object.assign(document.createElement('input'), { type: 'checkbox', checked, disabled: locked });
  cb.addEventListener('change', () => on(cb.checked));
  l.append(cb, document.createTextNode(text));
  wrap.appendChild(l);
  return wrap;
}

function select(wrap: HTMLElement, items: { value: number | string; text: string }[], value: unknown, locked: boolean, send: (v: number | string) => void): HTMLElement {
  const sel = document.createElement('select');
  sel.disabled = locked;
  let found = false;
  items.forEach((it, i) => {
    const o = Object.assign(document.createElement('option'), { value: String(i), textContent: it.text });
    if (!found && sameValue(it.value, value)) {
      o.selected = true;
      found = true;
    }
    sel.appendChild(o);
  });
  if (!found) {
    sel.prepend(Object.assign(document.createElement('option'), { value: '', textContent: String(value ?? ''), selected: true }));
  }
  sel.addEventListener('change', () => {
    const it = items[Number(sel.value)];
    if (it) send(it.value);
  });
  wrap.appendChild(sel);
  return wrap;
}

/** UI_TEXTSTYLE_INFIELD: bold / italic / underline toggles of an integer bit field. */
function textStyleField(e: Extract<DialogElement, { type: 'textstyle' }>, ctx: Ctx): HTMLElement {
  const p = ctx.params.get(e.param.name.toUpperCase());
  const wrap = place(document.createElement('div'), e.x, e.y, undefined, e.h);
  wrap.className = 'ui-segments ui-textstyle';
  if (e.gap !== null) wrap.style.gap = `${Math.max(0, e.gap - e.w)}px`;
  const v = Number(p?.value ?? 0);
  for (const [bit, label, css] of [[1, 'F', 'bold'], [2, 'K', 'italic'], [4, 'U', 'underline']] as const) {
    if (!(e.mask & bit)) continue; // faceCodeMask: which buttons exist
    const b = Object.assign(document.createElement('button'), { type: 'button', textContent: label, className: ((v & bit) ? 'on ' : '') + css });
    b.style.width = `${e.w}px`;
    b.disabled = !p || p.locked;
    b.addEventListener('click', () => ctx.cb.change(e.param, v ^ bit));
    wrap.appendChild(b);
  }
  return wrap;
}
