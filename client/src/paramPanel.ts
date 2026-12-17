// Parameter area (design "Fokus"): search, all / changed, defaults beside the values, a table
// name | description | value. Attributes (surface, building material, pen, fill, line type) are chosen
// with previews like in the settings dialog; Booleans as a check box; arrays are shown, not edited.

import { attributePicker, formatNumber, parseNumber } from './dialog';
import type { AttributeCatalogue, Param } from './types';
import { t } from './i18n';

export interface ParamPanelCallbacks {
  change(name: string, value: number | string): void;
  /** one parameter back to its default value */
  reset(name: string): void;
  /** all changed parameters back to their defaults */
  resetAll(): void;
}

const NUMERIC = new Set(['Length', 'Angle', 'RealNum', 'Integer', 'Material', 'PenColor', 'FillPattern', 'LineType', 'BuildingMaterial', 'Profile']);
const TYPE_NAMES: Record<string, string> = {
  Length: t('Länge'), Angle: t('Winkel'), RealNum: t('Zahl'), Integer: 'Integer', Boolean: t('Ja/Nein'), String: t('Text'), Material: t('Oberfläche'),
  BuildingMaterial: t('Baustoff'), PenColor: t('Stift'), FillPattern: t('Schraffur'), LineType: t('Linientyp'), Profile: t('Profil'), Dictionary: 'Dictionary',
};

/** kept between renders (every answer of the server draws the area anew) */
const state = { q: '', onlyChanged: false, compare: false };

export function renderParams(host: HTMLElement, params: Param[], defaults: Record<string, unknown> | null, cb: ParamPanelCallbacks, catalogue: AttributeCatalogue | null = null): void {
  const visible = params.filter(p => !p.hidden);
  const isChanged = (p: Param) => defaults !== null && p.type !== 'Title' && p.type !== 'Separator'
    && JSON.stringify(p.value) !== JSON.stringify(defaults[p.name]);
  const total = visible.filter(p => p.type !== 'Title' && p.type !== 'Separator').length;
  const changedCount = visible.filter(isChanged).length;

  // ---- sticky head: search, filter, defaults, reset
  const head = document.createElement('div');
  head.className = 'par-head';
  const search = document.createElement('div');
  search.className = 'par-search';
  const input = Object.assign(document.createElement('input'), { type: 'search', placeholder: t('Parameter suchen …'), value: state.q });
  input.setAttribute('aria-label', t('Parameter suchen'));
  search.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><span class="kbd-hint">/</span>';
  search.prepend(input);
  const line = document.createElement('div');
  line.className = 'par-filter';
  const seg = document.createElement('div');
  seg.className = 'seg-ctl';
  const bAll = Object.assign(document.createElement('button'), { type: 'button', textContent: t('Alle {n}', { n: total }) });
  const bCh = Object.assign(document.createElement('button'), { type: 'button', textContent: t('Geändert {n}', { n: changedCount }) });
  bAll.classList.toggle('on', !state.onlyChanged);
  bCh.classList.toggle('on', state.onlyChanged);
  seg.append(bAll, bCh);
  const cmp = document.createElement('label');
  cmp.className = 'par-compare';
  const cmpBox = Object.assign(document.createElement('input'), { type: 'checkbox', checked: state.compare });
  cmp.append(cmpBox, t('Vorgabewerte zeigen'));
  const resetAll = Object.assign(document.createElement('button'), { type: 'button', className: 'btn sm', textContent: t('Alle zurücksetzen'), disabled: changedCount === 0 });
  resetAll.addEventListener('click', () => cb.resetAll());
  line.append(seg, cmp, Object.assign(document.createElement('span'), { className: 'grow' }), resetAll);
  head.append(search, line);

  const cols = document.createElement('div');
  cols.className = 'par-cols';
  cols.replaceChildren(...[t('Name'), t('Beschreibung'), t('Wert')].map(c => Object.assign(document.createElement('span'), { textContent: c })));

  // ---- rows
  const rows: { el: HTMLElement; p: Param; changed: boolean }[] = [];
  for (const p of visible) {
    if (p.type === 'Separator') continue;
    if (p.type === 'Title') {
      const t = Object.assign(document.createElement('div'), { className: 'par-group', textContent: p.description || p.name });
      rows.push({ el: t, p, changed: false });
      continue;
    }
    const changed = isChanged(p);
    const row = document.createElement('div');
    row.className = `par-row${changed ? ' changed' : ''}${p.locked ? ' locked' : ''}${p.child ? ' child' : ''}`;
    const name = document.createElement('div');
    name.className = 'par-name';
    name.append(Object.assign(document.createElement('span'), { className: 'dot' }), Object.assign(document.createElement('span'), { className: 'mono', textContent: p.name, title: p.name }));
    const desc = document.createElement('div');
    desc.className = 'par-desc';
    const typeText = [TYPE_NAMES[p.type] ?? p.type, p.options?.values.length ? t('Werteliste') : '', p.dims ? 'Array' : ''].filter(Boolean).join(' · ');
    desc.append(Object.assign(document.createElement('div'), { className: p.bold ? 'bold' : '', textContent: p.description || p.name }),
      Object.assign(document.createElement('div'), { className: 'type', textContent: typeText }));
    const val = document.createElement('div');
    val.className = 'par-val';
    val.appendChild(attributePicker(p.type, p.value, p.locked, v => cb.change(p.name, v), catalogue) ?? inputFor(p, cb));
    if (changed && defaults) {
      const def = document.createElement('div');
      def.className = 'par-default';
      const b = Object.assign(document.createElement('button'), { type: 'button', textContent: '↺', title: t('Auf Vorgabe zurücksetzen'), disabled: p.locked });
      b.addEventListener('click', () => cb.reset(p.name));
      def.append(Object.assign(document.createElement('span'), { textContent: t('Vorgabe: {v}', { v: display(p, defaults[p.name]) }) }), b);
      val.appendChild(def);
    }
    row.append(name, desc, val);
    rows.push({ el: row, p, changed });
  }
  const empty = Object.assign(document.createElement('div'), { className: 'empty', textContent: t('Keine Parameter gefunden.') });

  // ---- filter without drawing anew (the search field keeps its focus)
  const apply = () => {
    const q = state.q.trim().toLowerCase();
    host.classList.toggle('compare', state.compare);
    let shown = 0;
    let group: HTMLElement | null = null;
    let groupHas = false;
    const closeGroup = () => { if (group) group.hidden = !groupHas || q !== '' || state.onlyChanged; };
    for (const r of rows) {
      if (r.p.type === 'Title') {
        closeGroup();
        group = r.el;
        groupHas = false;
        continue;
      }
      const hit = (!q || r.p.name.toLowerCase().includes(q) || (r.p.description ?? '').toLowerCase().includes(q)) && (!state.onlyChanged || r.changed);
      r.el.hidden = !hit;
      if (hit) {
        shown++;
        groupHas = true;
      }
    }
    closeGroup();
    empty.hidden = shown > 0;
  };
  input.addEventListener('input', () => { state.q = input.value; apply(); });
  bAll.addEventListener('click', () => { state.onlyChanged = false; bAll.classList.add('on'); bCh.classList.remove('on'); apply(); });
  bCh.addEventListener('click', () => { state.onlyChanged = true; bCh.classList.add('on'); bAll.classList.remove('on'); apply(); });
  cmpBox.addEventListener('change', () => { state.compare = cmpBox.checked; apply(); });

  const hadFocus = document.activeElement?.matches?.('#tab-par input[type=search]') ?? false;
  host.replaceChildren(head, cols, ...rows.map(r => r.el), empty);
  apply();
  if (hadFocus) input.focus();
}

/** Value as text: numbers in the dialog's format (lengths "2,500"), value lists with their description. */
function display(p: Param, v: unknown): string {
  if (v === null || v === undefined) return '–';
  if (typeof v === 'object') return '[…]';
  const i = p.options?.values.findIndex(x => String(x) === String(v)) ?? -1;
  if (i >= 0 && p.options?.descriptions?.[i]) return p.options.descriptions[i];
  if (typeof v === 'number') return p.type === 'Boolean' ? (v ? t('Ein') : t('Aus')) : formatNumber(p.type, v);
  return String(v);
}

function inputFor(p: Param, cb: ParamPanelCallbacks): HTMLElement {
  if (Array.isArray(p.value) || (p.value !== null && typeof p.value === 'object')) {
    return Object.assign(document.createElement('span'), { className: 'par-array', textContent: `Array [${p.dims?.[0] ?? '?'}${p.dims && p.dims[1] ? '×' + p.dims[1] : ''}]` });
  }
  const value = p.value as number | string | null;
  const opts = p.options;

  if (opts && opts.values.length && !opts.ranges.length && !opts.custom) {
    const sel = document.createElement('select');
    opts.values.forEach((v, i) => {
      const o = document.createElement('option');
      o.value = String(v);
      o.textContent = opts.descriptions?.[i] ?? (typeof v === 'number' ? formatNumber(p.type, v) : String(v));
      o.selected = String(v) === String(value) || (typeof v === 'number' && typeof value === 'number' && Math.abs(v - value) < 1e-9);
      sel.appendChild(o);
    });
    sel.disabled = p.locked;
    sel.addEventListener('change', () => cb.change(p.name, typeof opts.values[0] === 'number' ? Number(sel.value) : sel.value));
    return sel;
  }

  if (p.type === 'Boolean') {
    const cbx = Object.assign(document.createElement('input'), { type: 'checkbox', checked: Number(value) !== 0, disabled: p.locked });
    cbx.addEventListener('change', () => cb.change(p.name, cbx.checked ? 1 : 0));
    return cbx;
  }

  // text field: numbers with German comma; the value is taken on Enter or when leaving the field
  const inp = Object.assign(document.createElement('input'), { type: 'text', disabled: p.locked });
  const numeric = NUMERIC.has(p.type);
  inp.className = 'mono';
  inp.value = value === null ? '' : numeric ? formatNumber(p.type, Number(value)) : String(value);
  inp.inputMode = numeric ? 'decimal' : 'text';
  if (!numeric && opts?.values.length) {
    const list = document.createElement('datalist');
    list.id = 'dl-' + p.name;
    for (const v of opts.values) list.appendChild(Object.assign(document.createElement('option'), { value: String(v) }));
    document.body.appendChild(list);
    inp.setAttribute('list', list.id);
  }
  inp.addEventListener('keydown', e => { if (e.key === 'Enter') inp.blur(); });
  inp.addEventListener('change', () => {
    if (!numeric) {
      cb.change(p.name, inp.value);
      return;
    }
    const n = parseNumber(inp.value);
    if (Number.isFinite(n)) cb.change(p.name, n);
    else inp.value = value === null ? '' : formatNumber(p.type, Number(value)); // not a number: back to the value
  });
  return inp;
}
