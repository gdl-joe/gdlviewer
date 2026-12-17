// Graphical editing with 3D HOTSPOT groups (GDL Handbook 15.2.4 / 15.2.6, selfGDL HOTSPOT):
// length: base (1), moving (2), reference (3) — value = signed distance base → moving along the
//         direction reference → base (as in 2D, with x, y, z).
// angle:  base (4), moving (5), centre (6) and reference (7): centre → reference is the axis of
//         rotation; value = angle from centre→base to centre→moving, counter-clockwise about the
//         axis (right hand). No 512 in 3D: the axis direction gives the sense of rotation.
// Two coincident length handles with different directions move freely in their plane and edit
// both (Handbook 15.2.9); otherwise the parameter higher in the list wins (15.2.8).

import * as THREE from 'three';
import type { Hotspot } from './types';

export interface Group3 {
  kind: 'length' | 'angle';
  moving: Hotspot;
  base: Hotspot;
  /** reference point (length) or centre (angle) */
  anchor: Hotspot;
  /** angle: axis point (type 7) */
  axis?: Hotspot;
  param: string;
  idx: number[];
}

const v3 = (p: number[]) => new THREE.Vector3(p[0], p[1], p[2] ?? 0);
const same = (a: Hotspot, b: Hotspot) => a.param === b.param && (a.idx ?? []).join(',') === (b.idx ?? []).join(',');

/** Editing groups: every visible moving hotspot with the partners of the same parameter nearest in script order. */
export function groups3(list: Hotspot[]): Group3[] {
  const out: Group3[] = [];
  list.forEach((h, i) => {
    if (!h.param || h.hidden || (h.type !== 2 && h.type !== 5)) return;
    const kind = h.type === 2 ? 'length' : 'angle';
    const nearest = (type: number) => list
      .map((x, j) => ({ x, d: Math.abs(j - i) }))
      .filter(({ x }) => x.type === type && same(x, h))
      .sort((a, b) => a.d - b.d)[0]?.x;
    const base = nearest(kind === 'length' ? 1 : 4);
    const anchor = nearest(kind === 'length' ? 3 : 6);
    const axis = kind === 'angle' ? nearest(7) : undefined;
    if (!base || !anchor || (kind === 'angle' && !axis)) return;
    out.push({ kind, moving: h, base, anchor, axis, param: h.param, idx: h.idx ?? [] });
  });
  return out;
}

export function direction3(g: Group3): THREE.Vector3 {
  return v3(g.base.p).sub(v3(g.anchor.p)).normalize();
}

/** Handles: coincident length groups with different directions → one free handle (two groups). */
export function handles3(gs: Group3[], order: (param: string) => number): Group3[][] {
  const key = (g: Group3) => g.moving.p.map(v => v.toFixed(6)).join(',');
  const byPoint = new Map<string, Group3[]>();
  for (const g of gs) byPoint.set(key(g), [...(byPoint.get(key(g)) ?? []), g]);
  const out: Group3[][] = [];
  for (const list of byPoint.values()) {
    list.sort((a, b) => order(a.param) - order(b.param));
    const lengths = list.filter(g => g.kind === 'length');
    let pair: Group3[] | null = null;
    for (let i = 0; i < lengths.length && !pair; i++) {
      for (let j = i + 1; j < lengths.length && !pair; j++) {
        const a = lengths[i], b = lengths[j];
        if (a.param + a.idx !== b.param + b.idx && direction3(a).cross(direction3(b)).length() > 1e-6) pair = [a, b];
      }
    }
    out.push(pair ?? [list[0]]);
  }
  return out;
}

/**
 * Drag result for a pointer ray: position of the handle and the new value of each group, or null
 * when the ray runs parallel to the constraint.
 */
export function drag3(set: Group3[], ray: THREE.Ray): { p: THREE.Vector3; values: number[] } | null {
  const g = set[0];
  if (set.length > 1) {
    // free in the plane of both directions through the handle
    const n = direction3(set[0]).cross(direction3(set[1])).normalize();
    const hit = ray.intersectPlane(new THREE.Plane().setFromNormalAndCoplanarPoint(n, v3(g.moving.p)), new THREE.Vector3());
    if (!hit) return null;
    return { p: hit, values: set.map(s => hit.clone().sub(v3(s.base.p)).dot(direction3(s))) };
  }
  if (g.kind === 'length') {
    // point of the line base + t·d closest to the ray
    const b = v3(g.base.p), d = direction3(g);
    const w = b.clone().sub(ray.origin);
    const a = d.dot(ray.direction);
    const den = 1 - a * a;
    if (den < 1e-9) return null;
    const t = (a * w.dot(ray.direction) - w.dot(d)) / den;
    return { p: b.clone().addScaledVector(d, t), values: [t] };
  }
  // angle: on the plane through the centre perpendicular to the axis
  const c = v3(g.anchor.p);
  const n = v3(g.axis!.p).sub(c).normalize();
  const hit = ray.intersectPlane(new THREE.Plane().setFromNormalAndCoplanarPoint(n, c), new THREE.Vector3());
  if (!hit) return null;
  const flat = (p: THREE.Vector3) => p.clone().sub(c).projectOnPlane(n);
  const v0 = flat(v3(g.base.p)), v = flat(hit);
  if (v0.lengthSq() < 1e-18 || v.lengthSq() < 1e-18) return null;
  let deg = THREE.MathUtils.radToDeg(Math.atan2(n.dot(v0.clone().cross(v)), v0.dot(v)));
  deg = ((deg % 360) + 360) % 360;
  const r = flat(v3(g.moving.p)).length() || v0.length();
  return { p: c.clone().add(v.normalize().multiplyScalar(r)), values: [deg] };
}
