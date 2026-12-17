// 3D TEXT: letters as prisms in the x-y plane. three.js ships no fonts in its npm package,
// so the text is drawn with the browser's font on a canvas, its pixel outlines are traced
// (filled pixels always on the left → outlines counter-clockwise, holes clockwise),
// simplified and extruded. Size and anchor follow the floor plan text (planView.ts).

import * as THREE from 'three';

const PX = 160; // font size on the canvas
const cache = new Map<string, THREE.Shape[]>();

export interface Text3D {
  text: string;
  /** thickness in z */
  d: number;
  /** font size in metres */
  size: number;
  font: string;
  /** 1 top-left … 9 bottom-right */
  anchor: number;
  /** 1 bold, 2 italic */
  face: number;
}

export function textGeometry(t: Text3D): THREE.BufferGeometry | null {
  if (!t.text || !(t.size > 0)) return null;
  const shapes = textShapes(t);
  if (!shapes.length) return null;
  const g = Math.abs(t.d) > 1e-9
    ? new THREE.ExtrudeGeometry(shapes, { depth: Math.abs(t.d), bevelEnabled: false, curveSegments: 1 })
    : new THREE.ShapeGeometry(shapes);
  const s = t.size / PX;
  g.scale(s, s, 1);
  if (t.d < 0) g.translate(0, 0, t.d);
  return g;
}

/** Outlines in canvas pixels, origin at the anchor point, y up. */
function textShapes(t: Text3D): THREE.Shape[] {
  const key = `${t.font}|${t.face}|${t.anchor}|${t.text}`;
  const hit = cache.get(key);
  if (hit) return hit;
  const font = `${t.face & 2 ? 'italic ' : ''}${t.face & 1 ? 'bold ' : ''}${PX}px "${t.font}", Arial, sans-serif`;
  const probe = document.createElement('canvas').getContext('2d')!;
  probe.font = font;
  const w = Math.ceil(probe.measureText(t.text).width) + 8;
  const h = Math.ceil(PX * 1.4) + 8;
  const c = document.createElement('canvas');
  c.width = w;
  c.height = h;
  const g = c.getContext('2d', { willReadFrequently: true })!;
  g.font = font;
  const col = (t.anchor - 1) % 3;
  const row = Math.floor((t.anchor - 1) / 3);
  g.textAlign = (['left', 'center', 'right'] as const)[col] ?? 'left';
  g.textBaseline = (['top', 'middle', 'bottom'] as const)[row] ?? 'alphabetic';
  const ox = [4, w / 2, w - 4][col] ?? 4;
  const oy = [4, h / 2, h - 4][row] ?? h / 2;
  g.fillStyle = '#000';
  g.fillText(t.text, ox, oy);
  const data = g.getImageData(0, 0, w, h).data;
  const filled = (x: number, y: number) => x >= 0 && y >= 0 && x < w && y < h && data[(y * w + x) * 4 + 3] > 127;

  // unit edges around filled pixels, filled side on the left (y up: pixel row j spans -j-1 … -j)
  const next = new Map<string, [number, number][]>();
  const add = (x1: number, y1: number, x2: number, y2: number) => {
    const k = `${x1},${y1}`;
    const list = next.get(k);
    if (list) list.push([x2, y2]);
    else next.set(k, [[x2, y2]]);
  };
  for (let j = 0; j < h; j++) {
    for (let i = 0; i < w; i++) {
      if (!filled(i, j)) continue;
      if (!filled(i, j + 1)) add(i, -j - 1, i + 1, -j - 1);
      if (!filled(i + 1, j)) add(i + 1, -j - 1, i + 1, -j);
      if (!filled(i, j - 1)) add(i + 1, -j, i, -j);
      if (!filled(i - 1, j)) add(i, -j, i, -j - 1);
    }
  }
  const loops: THREE.Vector2[][] = [];
  for (const [start, targets] of next) {
    while (targets.length) {
      const [sx, sy] = start.split(',').map(Number);
      const loop: [number, number][] = [[sx, sy]];
      let cur = targets.pop()!;
      let guard = 0;
      while ((cur[0] !== sx || cur[1] !== sy) && guard++ < 1e6) {
        loop.push(cur);
        const list = next.get(`${cur[0]},${cur[1]}`);
        if (!list || !list.length) break;
        cur = list.pop()!;
      }
      const simple = simplify(loop, 1.2);
      if (simple.length >= 3) loops.push(simple.map(([x, y]) => new THREE.Vector2(x - ox, y + oy)));
    }
  }
  // outlines (counter-clockwise) take the holes that lie inside them
  const outers = loops.filter(l => THREE.ShapeUtils.area(l) > 0).sort((a, b) => THREE.ShapeUtils.area(a) - THREE.ShapeUtils.area(b));
  const holes = loops.filter(l => THREE.ShapeUtils.area(l) < 0);
  const shapes = outers.map(o => new THREE.Shape(o));
  for (const hole of holes) {
    const i = outers.findIndex(o => inside(hole[0], o));
    if (i >= 0) shapes[i].holes.push(new THREE.Path(hole));
  }
  cache.set(key, shapes);
  return shapes;
}

/** Douglas–Peucker on a closed loop (split at the point farthest from the first). */
function simplify(loop: [number, number][], eps: number): [number, number][] {
  if (loop.length < 4) return loop;
  let far = 0, best = -1;
  for (let i = 1; i < loop.length; i++) {
    const d = (loop[i][0] - loop[0][0]) ** 2 + (loop[i][1] - loop[0][1]) ** 2;
    if (d > best) { best = d; far = i; }
  }
  const a = dp(loop.slice(0, far + 1), eps);
  const b = dp([...loop.slice(far), loop[0]], eps);
  return [...a.slice(0, -1), ...b.slice(0, -1)];
}

function dp(pts: [number, number][], eps: number): [number, number][] {
  if (pts.length < 3) return pts;
  const [x1, y1] = pts[0], [x2, y2] = pts[pts.length - 1];
  const len = Math.hypot(x2 - x1, y2 - y1) || 1;
  let idx = 0, max = 0;
  for (let i = 1; i < pts.length - 1; i++) {
    const d = Math.abs((x2 - x1) * (y1 - pts[i][1]) - (x1 - pts[i][0]) * (y2 - y1)) / len;
    if (d > max) { max = d; idx = i; }
  }
  if (max <= eps) return [pts[0], pts[pts.length - 1]];
  return [...dp(pts.slice(0, idx + 1), eps).slice(0, -1), ...dp(pts.slice(idx), eps)];
}

function inside(p: THREE.Vector2, poly: THREE.Vector2[]): boolean {
  let r = false;
  for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
    const a = poly[i], b = poly[j];
    if ((a.y > p.y) !== (b.y > p.y) && p.x < ((b.x - a.x) * (p.y - a.y)) / (b.y - a.y) + a.x) r = !r;
  }
  return r;
}
