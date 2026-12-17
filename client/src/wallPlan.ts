// Wall piece around a door or window in the floor plan (server: ModelService::openingWall2d).
//
// Opening = default rectangle (A + oversize, across the whole wall) ∪ the object's WALLHOLE2 polygons; a 2D script
// that contains WALLHOLE2 has no default rectangle (Archicad 27, run 9: then only its WALLHOLE2 polygons cut);
// the object's WALLBLOCK2 polygons extend the wall again (Reference 28 "2D Related Challenges": they
// are not cut by the object's own wall holes and draw no contour). Skins are filled without the
// opening; face lines are interrupted by it; edges of the opening inside the wall get the end face
// pen of their skin, except where a WALLBLOCK2 covers them. The ends of the piece stay open.

import polygonClipping, { type MultiPolygon, type Polygon } from 'polygon-clipping';
import type { Plan, PlanItem } from './types';

type Pt = [number, number];

const EPS = 1e-7;

export function wallItems(plan: Plan): PlanItem[] {
  const w = plan.wall;
  if (!w) return [];
  const ring = (pts: Pt[]): Pt[] => [...pts, pts[0]];
  const holes: Polygon[] = [];
  if (w.hole) {
    const [hx0, hx1] = w.hole;
    holes.push([ring([[hx0, w.bottom - 0.01], [hx1, w.bottom - 0.01], [hx1, w.top + 0.01], [hx0, w.top + 0.01]])]);
  }
  for (const loops of plan.wallParts?.holes ?? []) for (const l of loops) if (l.length >= 3) holes.push([ring(l)]);
  const blocks: Polygon[] = [];
  for (const loops of plan.wallParts?.blocks ?? []) for (const l of loops) if (l.length >= 3) blocks.push([ring(l)]);
  let hole: MultiPolygon;
  let block: MultiPolygon = [];
  try {
    hole = holes.length ? polygonClipping.union(holes[0], ...holes.slice(1)) : [];
    if (blocks.length) block = polygonClipping.union(blocks[0], ...blocks.slice(1));
  } catch {
    return [];
  }
  const items: PlanItem[] = [];

  // skin fills without the opening
  for (const sk of w.skins) {
    let rest: MultiPolygon;
    try {
      rest = polygonClipping.difference([ring([[w.x0, sk.bottom], [w.x1, sk.bottom], [w.x1, sk.top], [w.x0, sk.top]])], hole);
    } catch {
      continue;
    }
    for (const poly of rest) {
      const loops = poly.map(r => r.slice(0, -1) as Pt[]);
      items.push({ t: 'path', pts: loops.flat(), loops, closed: true, fill: sk.fill });
    }
  }

  // face lines, interrupted by the opening
  for (const f of w.faces) {
    const [a, b] = f.pts as Pt[];
    for (const [p, q] of pieces(a, b, hole, [], [])) {
      if (!within(mid(p, q), hole, true)) items.push({ ...f, pts: [p, q] });
    }
  }

  // edges of the opening inside the wall, split at the skin borders
  const borders = w.skins.flatMap(s => [s.top, s.bottom]);
  for (const poly of hole) {
    for (const r of poly) {
      for (let i = 0; i + 1 < r.length; i++) {
        for (const [p, q] of pieces(r[i] as Pt, r[i + 1] as Pt, [], borders, [w.x0, w.x1])) {
          const m = mid(p, q);
          if (m[1] >= w.top - EPS || m[1] <= w.bottom + EPS || m[0] <= w.x0 + EPS || m[0] >= w.x1 - EPS) continue;
          if (block.length && within(m, block, true)) continue;
          const sk = w.skins.find(s => m[1] <= s.top + EPS && m[1] >= s.bottom - EPS);
          if (sk?.end) items.push({ t: 'path', pts: [p, q], closed: false, stroke: sk.end });
        }
      }
    }
  }
  return items;
}

const mid = (p: Pt, q: Pt): Pt => [(p[0] + q[0]) / 2, (p[1] + q[1]) / 2];

/** p–q split where it crosses the edges of `cut`, the lines y = ys and x = xs. */
function pieces(p: Pt, q: Pt, cut: MultiPolygon, ys: number[], xs: number[]): [Pt, Pt][] {
  const ts = [0, 1];
  const dx = q[0] - p[0], dy = q[1] - p[1];
  for (const y of ys) if (Math.abs(dy) > EPS) ts.push((y - p[1]) / dy);
  for (const x of xs) if (Math.abs(dx) > EPS) ts.push((x - p[0]) / dx);
  for (const poly of cut) {
    for (const r of poly) {
      for (let i = 0; i + 1 < r.length; i++) {
        const [ax, ay] = r[i], [bx, by] = r[i + 1];
        const ex = bx - ax, ey = by - ay;
        const den = dx * ey - dy * ex;
        if (Math.abs(den) < 1e-12) continue;
        const t = ((ax - p[0]) * ey - (ay - p[1]) * ex) / den;
        const u = ((ax - p[0]) * dy - (ay - p[1]) * dx) / den;
        if (u >= -EPS && u <= 1 + EPS) ts.push(t);
      }
    }
  }
  const sorted = [...new Set(ts.filter(t => t >= 0 && t <= 1).map(t => Math.round(t * 1e9) / 1e9))].sort((a, b) => a - b);
  const at = (t: number): Pt => [p[0] + dx * t, p[1] + dy * t];
  const out: [Pt, Pt][] = [];
  for (let k = 0; k + 1 < sorted.length; k++) if (sorted[k + 1] - sorted[k] > 1e-9) out.push([at(sorted[k]), at(sorted[k + 1])]);
  return out;
}

/** Point inside the region (even-odd over all rings); `closed`: points on an edge count as inside. */
function within(pt: Pt, region: MultiPolygon, closed: boolean): boolean {
  let inside = false;
  for (const poly of region) {
    for (const r of poly) {
      for (let i = 0, j = r.length - 1; i < r.length; j = i++) {
        const [xi, yi] = r[i], [xj, yj] = r[j];
        if (closed && onSegment(pt, [xj, yj], [xi, yi])) return true;
        if ((yi > pt[1]) !== (yj > pt[1]) && pt[0] < ((xj - xi) * (pt[1] - yi)) / (yj - yi) + xi) inside = !inside;
      }
    }
  }
  return inside;
}

function onSegment(p: Pt, a: Pt, b: Pt): boolean {
  const len = Math.hypot(b[0] - a[0], b[1] - a[1]);
  if (len < EPS) return Math.hypot(p[0] - a[0], p[1] - a[1]) < 1e-6;
  const cross = Math.abs((b[0] - a[0]) * (p[1] - a[1]) - (b[1] - a[1]) * (p[0] - a[0])) / len;
  if (cross > 1e-6) return false;
  const t = ((p[0] - a[0]) * (b[0] - a[0]) + (p[1] - a[1]) * (b[1] - a[1])) / (len * len);
  return t >= -1e-9 && t <= 1 + 1e-9;
}
