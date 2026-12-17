// Graphical editing with HOTSPOT2 groups (GDL Handbook 15.2.3, selfGDL HOTSPOT2):
// length: base (1), moving (2), reference (3) — value = signed distance base → moving along the
//         direction reference → base; with 1024 in paper millimetres.
// angle:  base (4), moving (5), centre (6) — value = angle centre→base to centre→moving,
//         counter-clockwise, 0–360°, 512 (at the centre) clockwise — measured in Archicad 27 (Lauf 5).

import type { Hotspot } from './types';

export interface EditGroup {
  kind: 'length' | 'angle';
  moving: Hotspot;
  base: Hotspot;
  /** reference point (length) or centre (angle) */
  anchor: Hotspot;
  param: string;
  idx: number[];
  paper: boolean;
  clockwise: boolean;
}

const same = (a: Hotspot, b: Hotspot) => a.param === b.param && (a.idx ?? []).join(',') === (b.idx ?? []).join(',');

/** Editing groups: every visible moving hotspot with the base and anchor of the same parameter nearest in script order. */
export function editGroups(list: Hotspot[]): EditGroup[] {
  const out: EditGroup[] = [];
  list.forEach((h, i) => {
    if (!h.param || h.hidden || (h.type !== 2 && h.type !== 5)) return;
    const kind = h.type === 2 ? 'length' : 'angle';
    const nearest = (type: number) => list
      .map((x, j) => ({ x, d: Math.abs(j - i) }))
      .filter(({ x }) => x.type === type && same(x, h))
      .sort((a, b) => a.d - b.d)[0]?.x;
    const base = nearest(kind === 'length' ? 1 : 4);
    const anchor = nearest(kind === 'length' ? 3 : 6);
    if (!base || !anchor) return;
    out.push({ kind, moving: h, base, anchor, param: h.param, idx: h.idx ?? [], paper: Boolean(h.paper || base.paper || anchor.paper), clockwise: Boolean(anchor.clockwise || h.clockwise) });
  });
  return out;
}

/** Point the moving hotspot snaps to for a pointer position, and the resulting parameter value. */
export function dragTo(g: EditGroup, x: number, y: number, scale: number): { p: [number, number]; value: number } {
  const [bx, by] = g.base.p;
  const [ax, ay] = g.anchor.p;
  if (g.kind === 'length') {
    let dx = bx - ax, dy = by - ay;
    const len = Math.hypot(dx, dy) || 1;
    dx /= len; dy /= len;
    const t = (x - bx) * dx + (y - by) * dy;
    return { p: [bx + t * dx, by + t * dy], value: g.paper ? t * 1000 / scale : t };
  }
  // angle around the centre (anchor), measured from the base direction
  const r = Math.hypot(g.moving.p[0] - ax, g.moving.p[1] - ay) || 1;
  const a0 = Math.atan2(by - ay, bx - ax);
  const a = Math.atan2(y - ay, x - ax);
  let deg = ((a - a0) * 180) / Math.PI;
  if (g.clockwise) deg = -deg;
  deg = ((deg % 360) + 360) % 360;
  return { p: [ax + r * Math.cos(a), ay + r * Math.sin(a)], value: deg };
}

/**
 * Handles to drag: coincident moving points of two length groups with different directions form
 * one free handle editing both (Handbook 15.2.9); otherwise one handle per group, and of coincident
 * ones the parameter higher in the parameter list wins (Handbook 15.2.8).
 */
export function handles(groups: EditGroup[], order: (param: string) => number): EditGroup[][] {
  const key = (g: EditGroup) => g.moving.p.map(v => v.toFixed(6)).join(',');
  const byPoint = new Map<string, EditGroup[]>();
  for (const g of groups) byPoint.set(key(g), [...(byPoint.get(key(g)) ?? []), g]);
  const out: EditGroup[][] = [];
  for (const list of byPoint.values()) {
    list.sort((a, b) => order(a.param) - order(b.param));
    const lengths = list.filter(g => g.kind === 'length');
    const pair = lengths.find((a, i) => lengths.slice(i + 1).some(b => b.param + b.idx !== a.param + a.idx && !parallel(a, b)));
    if (pair) {
      const other = lengths.find(b => b !== pair && b.param + b.idx !== pair.param + pair.idx && !parallel(pair, b))!;
      out.push([pair, other]);
    } else {
      out.push([list[0]]);
    }
  }
  // drawn in this order: the winners of the parameter order last, i.e. on top
  return out.sort((a, b) => order(b[0].param) - order(a[0].param));
}

function direction(g: EditGroup): [number, number] {
  const dx = g.base.p[0] - g.anchor.p[0], dy = g.base.p[1] - g.anchor.p[1];
  const l = Math.hypot(dx, dy) || 1;
  return [dx / l, dy / l];
}

function parallel(a: EditGroup, b: EditGroup): boolean {
  const [ax, ay] = direction(a), [bx, by] = direction(b);
  return Math.abs(ax * by - ay * bx) < 1e-6;
}

/** Combined free handle: each group takes the pointer's projection on its own direction. */
export function dragFree(gs: EditGroup[], x: number, y: number, scale: number): { p: [number, number]; values: number[] } {
  const values = gs.map(g => dragTo(g, x, y, scale).value);
  // position: start point moved by the change along each direction
  let px = gs[0].moving.p[0], py = gs[0].moving.p[1];
  gs.forEach((g, i) => {
    const [dx, dy] = direction(g);
    const before = dragTo(g, g.moving.p[0], g.moving.p[1], scale).value;
    const d = (values[i] - before) * (g.paper ? scale / 1000 : 1);
    px += d * dx;
    py += d * dy;
  });
  return { p: [px, py], values };
}
