// PROJECT2 in the floor plan, top view (projection code 3): the 3D model (computed again with
// GLOB_CONTEXT 2, one model per PARAMETERS set) as vector lines and filled polygons.
//
// Parts (selfGDL PROJECT2{3} status): 1 cut polygons, 2 cut edges, 4 view polygons, 8 view edges;
// plain PROJECT2 / PROJECT2{2} = 15. Cut polygons are the faces made by CUT… commands that count as
// cut surfaces (status bit 2 not set) — sceneBuilder marks them (markSections). Method = mask & 3:
// 1 wire frame (all model edges), 2 hidden lines, 3 shading (view polygons only here).
//
// Model edges = boundary edges, creases (> 35°: facets of arcs from RESOL ≥ 11 count as smooth, as
// Archicad hides the side edges of arc segments by their status) and silhouettes. Visibility: against a height field
// of the model rendered from above (viewer.heightField). View polygons: outline of the covered pixels.

import * as THREE from 'three';

/** script and line of the body (open sources only) */
export type Src = [string, number] | undefined;
/** x1, y1, z1, x2, y2, z2, cut edge (1) or view edge (0), pen of the body (3D attributes), source of the body */
export type Edge3 = [number, number, number, number, number, number, number, number, Src];
/** x1, y1, x2, y2 in plan coordinates, cut edge (1) or view edge (0), pen of the body, source of the body */
export type Seg2 = [number, number, number, number, number, number, Src];
export type Loop = [number, number][];

interface Tri {
  p: [THREE.Vector3, THREE.Vector3, THREE.Vector3];
  n: THREE.Vector3;
  section: boolean;
  /** mesh number: edges are found per body (bodies touching each other must not share edges) */
  body: number;
  /** pen of the body (PEN in the 3D script) */
  pen: number;
  /** surface colour of the face (cut polygons with 3D attributes) */
  color: string;
  /** script and line of the body (click to the source) */
  src: Src;
}

const UP = new THREE.Vector3(0, 0, 1);

/** All triangles of the visible meshes in world coordinates; section = made by a cut (marked material). */
export function collectTriangles(root: THREE.Object3D): Tri[] {
  const out: Tri[] = [];
  let body = 0;
  root.updateMatrixWorld(true);
  root.traverse(o => {
    const mesh = o as THREE.Mesh;
    if (!mesh.isMesh || !mesh.visible) return;
    body++;
    const g = mesh.geometry;
    const pos = g.getAttribute('position');
    if (!pos) return;
    const index = g.getIndex();
    const mats = Array.isArray(mesh.material) ? mesh.material : [mesh.material];
    const count = index ? index.count : pos.count;
    const materialAt = (t: number): THREE.Material | undefined => {
      if (!Array.isArray(mesh.material)) return mats[0];
      const gr = g.groups.find(x => t >= x.start && t < x.start + x.count);
      return mats[gr?.materialIndex ?? 0];
    };
    for (let t = 0; t + 2 < count; t += 3) {
      const p = [0, 1, 2].map(k => new THREE.Vector3().fromBufferAttribute(pos, index ? index.getX(t + k) : t + k).applyMatrix4(mesh.matrixWorld)) as Tri['p'];
      const n = new THREE.Vector3().subVectors(p[1], p[0]).cross(new THREE.Vector3().subVectors(p[2], p[0]));
      if (n.lengthSq() < 1e-20) continue;
      const m = materialAt(t);
      out.push({ p, n: n.normalize(), section: m?.userData?.sectionFace === true, body, pen: Number(mesh.userData.pen ?? 1) || 1, color: m?.userData?.surfaceColor ?? '#bfbfbf', src: mesh.userData.src as Src });
    }
  });
  return out;
}

/**
 * Triangle edges on their carrier lines, each line split at all end points; per piece the faces
 * that really border it (Boolean results contain T-junctions, so end points do not match).
 */
export function linePieces(tris: Tri[], visit: (a: THREE.Vector3, b: THREE.Vector3, faces: Tri[], line: object) => void): void {
  // per body
  const bodies = new Map<number, Tri[]>();
  for (const t of tris) {
    const list = bodies.get(t.body);
    if (list) list.push(t);
    else bodies.set(t.body, [t]);
  }
  if (bodies.size > 1) {
    for (const list of bodies.values()) linePieces(list.map(t => ({ ...t, body: 0 })), visit);
    return;
  }
  const lines = new Map<string, { d: THREE.Vector3; c: THREE.Vector3; items: { t0: number; t1: number; tri: Tri }[] }>();
  for (const tri of tris) {
    for (const [p, q] of [[tri.p[0], tri.p[1]], [tri.p[1], tri.p[2]], [tri.p[2], tri.p[0]]]) {
      const d = new THREE.Vector3().subVectors(q, p);
      const len = d.length();
      if (len < 1e-9) continue;
      d.divideScalar(len);
      if (d.x < -1e-9 || (Math.abs(d.x) <= 1e-9 && (d.y < -1e-9 || (Math.abs(d.y) <= 1e-9 && d.z < 0)))) d.negate();
      const tp = p.dot(d), tq = q.dot(d);
      const c = p.clone().addScaledVector(d, -tp);
      const key = `${Math.round(d.x * 1e4)},${Math.round(d.y * 1e4)},${Math.round(d.z * 1e4)}|${Math.round(c.x * 1e5)},${Math.round(c.y * 1e5)},${Math.round(c.z * 1e5)}`;
      let line = lines.get(key);
      if (!line) lines.set(key, line = { d: d.clone(), c, items: [] });
      line.items.push({ t0: Math.min(tp, tq), t1: Math.max(tp, tq), tri });
    }
  }
  for (const line of lines.values()) {
    const { d, c, items } = line;
    const ts = [...new Set(items.flatMap(i => [i.t0, i.t1]).map(t => Math.round(t * 1e6) / 1e6))].sort((x, y) => x - y);
    for (let k = 0; k + 1 < ts.length; k++) {
      const a = ts[k], b = ts[k + 1];
      if (b - a < 1e-6) continue;
      const mid = (a + b) / 2;
      const faces = items.filter(i => i.t0 - 1e-7 <= mid && mid <= i.t1 + 1e-7).map(i => i.tri);
      if (faces.length) visit(c.clone().addScaledVector(d, a), c.clone().addScaledVector(d, b), faces, line);
    }
  }
}

/**
 * Edges of a Boolean result for the 3D view: borders and creases (> creaseDeg) found per carrier line, so that
 * the T-junctions of the CSG do not show as edges (THREE.EdgesGeometry draws an edge with a T-junction on its
 * other side as a border — e.g. a pipe connection).
 */
export function creaseEdges(geometry: THREE.BufferGeometry, creaseDeg = 25): THREE.BufferGeometry {
  const pos = geometry.getAttribute('position');
  const index = geometry.getIndex();
  const count = index ? index.count : pos.count;
  const tris: Tri[] = [];
  const area = new Map<Tri, number>(); // height of the triangle (see below)
  const bounds = new THREE.Box3();
  for (let t = 0; t + 2 < count; t += 3) {
    const p = [0, 1, 2].map(k => new THREE.Vector3().fromBufferAttribute(pos, index ? index.getX(t + k) : t + k)) as Tri['p'];
    const n = new THREE.Vector3().subVectors(p[1], p[0]).cross(new THREE.Vector3().subVectors(p[2], p[0]));
    if (n.lengthSq() < 1e-20) continue;
    const tri: Tri = { p, n: n.clone().normalize(), section: false, body: 0, pen: 1, color: '', src: undefined };
    // height over the longest side: a needle of the CSG has (almost) none, whatever its length
    area.set(tri, n.length() / Math.max(p[0].distanceTo(p[1]), p[1].distanceTo(p[2]), p[2].distanceTo(p[0])));
    for (const q of p) bounds.expandByPoint(q);
    tris.push(tri);
  }
  // slivers of the CSG (height far below the model size): their normal is numerical noise, they do not decide edges
  const minArea = Math.max(1e-6, bounds.getSize(new THREE.Vector3()).length() * 1e-5);
  const cos = Math.cos(THREE.MathUtils.degToRad(creaseDeg));
  const out: number[] = [];
  const single: { a: THREE.Vector3; b: THREE.Vector3; face: Tri }[] = [];
  linePieces(tris, (a, b, all) => {
    const faces = all.filter(f => (area.get(f) ?? 0) >= minArea);
    // only slivers, or one real face with slivers beside it: the real neighbour lies beyond the sliver — a CSG
    // result is closed, so this is no border
    if (!faces.length || (faces.length === 1 && all.length > 1)) return;
    // two faces at a shallow angle: no edge (|cos|: the winding of a face may be flipped, as in modelEdges)
    if (faces.length === 2 && Math.abs(faces[0].n.dot(faces[1].n)) >= cos) return;
    if (faces.length === 1) single.push({ a: a.clone(), b: b.clone(), face: faces[0] });
    else out.push(a.x, a.y, a.z, b.x, b.y, b.z);
  });
  // a piece with one face may still have a neighbour whose edge landed on a slightly different carrier line
  // (rounding of the CSG): look for an almost coincident edge of another face within a tolerance
  if (single.length) {
    const box = new THREE.Box3();
    for (const t of tris) for (const p of t.p) box.expandByPoint(p);
    const size = box.getSize(new THREE.Vector3()).length() || 1;
    const tol = size * 1e-5;
    const cell = size / 64;
    const grid = new Map<string, { p: THREE.Vector3; q: THREE.Vector3; tri: Tri }[]>();
    const keyOf = (x: number, y: number, z: number) => `${Math.floor(x / cell)},${Math.floor(y / cell)},${Math.floor(z / cell)}`;
    for (const tri of tris) {
      if ((area.get(tri) ?? 0) < minArea) continue;
      for (const [p, q] of [[tri.p[0], tri.p[1]], [tri.p[1], tri.p[2]], [tri.p[2], tri.p[0]]]) {
        const len = p.distanceTo(q);
        const steps = Math.min(64, Math.ceil(len / cell));
        const seen = new Set<string>();
        for (let k = 0; k <= steps; k++) {
          const t = k / Math.max(1, steps);
          const key = keyOf(p.x + (q.x - p.x) * t, p.y + (q.y - p.y) * t, p.z + (q.z - p.z) * t);
          if (seen.has(key)) continue;
          seen.add(key);
          const list = grid.get(key);
          if (list) list.push({ p, q, tri });
          else grid.set(key, [{ p, q, tri }]);
        }
      }
    }
    const seg = new THREE.Line3();
    const tmp = new THREE.Vector3();
    const mid = new THREE.Vector3();
    for (const s of single) {
      mid.addVectors(s.a, s.b).multiplyScalar(0.5);
      const dir = new THREE.Vector3().subVectors(s.b, s.a).normalize();
      let smooth = false;
      // the cell of the midpoint and its neighbours (a line on a cell border belongs to both sides)
      const near: { p: THREE.Vector3; q: THREE.Vector3; tri: Tri }[] = [];
      for (const dx of [-1, 0, 1]) for (const dy of [-1, 0, 1]) for (const dz of [-1, 0, 1]) {
        near.push(...(grid.get(keyOf(mid.x + dx * cell, mid.y + dy * cell, mid.z + dz * cell)) ?? []));
      }
      for (const c of near) {
        if (c.tri === s.face) continue;
        const d = new THREE.Vector3().subVectors(c.q, c.p).normalize();
        if (Math.abs(d.dot(dir)) < 0.9999) continue;
        seg.set(c.p, c.q);
        if (seg.closestPointToPoint(mid, true, tmp).distanceTo(mid) > tol) continue;
        if (Math.abs(c.tri.n.dot(s.face.n)) >= cos) { smooth = true; break; }
      }
      if (!smooth) out.push(s.a.x, s.a.y, s.a.z, s.b.x, s.b.y, s.b.z);
    }
  }
  const g = new THREE.BufferGeometry();
  g.setAttribute('position', new THREE.Float32BufferAttribute(out, 3));
  return g;
}

/** Model edges seen from above; a piece next to a cut face is a cut edge. Adjacent pieces are joined. */
export function modelEdges(tris: Tri[], creaseDeg = 35): Edge3[] {
  const cosCrease = Math.cos(THREE.MathUtils.degToRad(creaseDeg));
  const out: Edge3[] = [];
  const keep = (fs: Tri[]): boolean => {
    if (fs.length !== 2) return true; // open border or more than two faces
    const [n1, n2] = [fs[0].n, fs[1].n];
    const cos = Math.abs(n1.dot(n2)); // |cos|: the winding of a face may be flipped
    if (cos < cosCrease) return true;
    // silhouette; a border between a cut face and a view face in one plane is not drawn (not
    // documented, and Boolean results then show triangulation pieces)
    // facing up (+1), down (−1) or edge-on (0, with a tolerance against the numerical noise of near
    // vertical facets): a silhouette lies between a face turned up and one turned down
    const facing = (n: THREE.Vector3) => (n.dot(UP) > 1e-3 ? 1 : n.dot(UP) < -1e-3 ? -1 : 0);
    const [f1, f2] = [facing(n1), facing(n2)];
    if (f1 * f2 < 0) return true;
    // a facet exactly edge-on (cylinder in the isometric view): the outline runs along its edges —
    // only next to a clearly turned face, so that noise of nearly vertical Boolean facets stays out
    return (f1 === 0 && Math.abs(n2.dot(UP)) > 0.02) || (f2 === 0 && Math.abs(n1.dot(UP)) > 0.02);
  };
  let last: Edge3 | null = null;
  let lastLine: object | null = null;
  linePieces(tris, (a, b, faces, line) => {
    if (!keep(faces)) return;
    const cls = faces.some(f => f.section) ? 1 : 0;
    // join with the previous piece of the same carrier line and class (pieces come in order along a line)
    if (last && line === lastLine && last[6] === cls && last[8] === faces[0].src && Math.abs(last[3] - a.x) < 1e-7 && Math.abs(last[4] - a.y) < 1e-7 && Math.abs(last[5] - a.z) < 1e-7) {
      last[3] = b.x; last[4] = b.y; last[5] = b.z;
      return;
    }
    last = [a.x, a.y, a.z, b.x, b.y, b.z, cls, faces[0].pen, faces[0].src];
    lastLine = line;
    out.push(last);
  });
  return out;
}

/** Outlines of the cut polygons (plan coordinates): pieces bordered by exactly one cut face, chained. */
export function sectionLoops(tris: Tri[]): Loop[] {
  const cut = tris.filter(t => t.section && Math.abs(t.n.z) > 1e-6); // vertical cut faces have no area in plan
  const segs: [number, number, number, number][] = [];
  linePieces(cut, (a, b, faces) => {
    if (faces.length === 1 && Math.hypot(b.x - a.x, b.y - a.y) > 1e-7) segs.push([a.x, a.y, b.x, b.y]);
  });
  return chain(segs);
}

/** Cut polygons per surface colour of the cut faces (3D attributes, no modifier 32). */
export function sectionLoopsByColor(tris: Tri[]): Map<string, Loop[]> {
  const by = new Map<string, Tri[]>();
  for (const t of tris) if (t.section) by.set(t.color, [...(by.get(t.color) ?? []), t]);
  return new Map([...by].map(([c, list]) => [c, sectionLoops(list)]));
}

/**
 * World → view coordinates of a PROJECT2 projection code at the view direction `angle` (Archicad
 * "Blickrichtung": direction from the object to the camera; 270 = camera in front, looking towards +y):
 * x, y = drawing, z grows towards the viewer — the visibility tests (height field) look along −z.
 * Measured in Archicad 27 (reference Lauf 4b, PROJECT2 sheet fitted pixel by pixel): top view 3 turns
 * with the angle, −3 is mirrored in y; side view 4 (and the undocumented 1) as seen from the angle, 5 is
 * 4 turned by 180°. Axonometries (images of the unit axes): 6 frontal x 0°, y 45° half length; 7 isometric
 * x −30°, y 30°, all unshortened; 8 monometric x −30°, y 60°; 9 dimetric x −7°, y 42° half length;
 * z always vertical, length 1. Bottom variants: the depth axis turned downwards. Unknown codes: top view.
 */
export function viewMatrix(code: number, angle: number): THREE.Matrix4 {
  const below = code < 0;
  const c = Math.abs(code);
  const rad = THREE.MathUtils.degToRad;
  type V3 = [number, number, number];
  let rows: [V3, V3, V3];
  const ortho = (yaw: number, pitch: number): [V3, V3, V3] => {
    // b: towards the viewer, r = z × b (drawing x), u = b × r (drawing y)
    const b = new THREE.Vector3(Math.cos(rad(yaw)) * Math.cos(rad(pitch)), Math.sin(rad(yaw)) * Math.cos(rad(pitch)), Math.sin(rad(pitch)));
    const r = new THREE.Vector3(0, 0, 1).cross(b).normalize();
    const u = b.clone().cross(r);
    return [r.toArray() as V3, u.toArray() as V3, b.toArray() as V3];
  };
  const affine = (a1: V3, a2: V3): [V3, V3, V3] => {
    // depth along the projection rays (a1 × a2), viewer above (below for negative codes)
    const w = new THREE.Vector3(...a1).cross(new THREE.Vector3(...a2)).normalize();
    if ((w.z < 0) !== below) w.negate();
    return [a1, a2, w.toArray() as V3];
  };
  const s45 = Math.SQRT1_2;
  const c30 = Math.sqrt(3) / 2;
  const flip = (a2: V3): V3 => (below ? [-a2[0], -a2[1], a2[2]] : a2);
  switch (c) {
    case 1:
    case 4:
      rows = ortho(270, 0);
      break;
    case 5: {
      // side view 2: side view turned by 180° (Archicad, Lauf 4b)
      const [a, b, d] = ortho(270, 0);
      rows = [[-a[0], -a[1], -a[2]], [-b[0], -b[1], -b[2]], d];
      break;
    }
    case 6:
      // frontal (cabinet): y at 45°, half length (Archicad, Lauf 4b)
      rows = affine([1, 0.5 * s45, 0], flip([0, 0.5 * s45, 1]));
      break;
    case 7:
      // isometric, axes unshortened: x at −30°, y at +30° (Archicad, Lauf 4b)
      rows = affine([c30, c30, 0], flip([-0.5, 0.5, 1]));
      break;
    case 8:
      // monometric: plan turned 30° (x at −30°, y at 60°), z unshortened (Archicad, Lauf 4b)
      rows = affine([c30, 0.5, 0], flip([-0.5, c30, 1]));
      break;
    case 9:
      rows = affine([Math.cos(rad(7)), 0.5 * Math.cos(rad(42)), 0], flip([-Math.sin(rad(7)), 0.5 * Math.sin(rad(42)), 1]));
      break;
    default:
      // bottom view: mirrored in y (Archicad, Lauf 4b)
      rows = below ? [[1, 0, 0], [0, -1, 0], [0, 0, -1]] : [[1, 0, 0], [0, 1, 0], [0, 0, 1]];
  }
  const [a, b, d] = rows;
  const m = new THREE.Matrix4().set(a[0], a[1], a[2], 0, b[0], b[1], b[2], 0, d[0], d[1], d[2], 0, 0, 0, 0, 1);
  // turn the model so that the camera stands at 270°
  return m.multiply(new THREE.Matrix4().makeRotationZ(rad(270 - angle)));
}

/**
 * Closed loops from unordered segments. End points match to 0,01 mm — also across a rounding border
 * (neighbouring grid cells), Boolean results put the same point a few 1e-6 m apart.
 */
function chain(segs: [number, number, number, number][]): Loop[] {
  const cell = (x: number, y: number): [number, number] => [Math.round(x * 1e5), Math.round(y * 1e5)];
  const at = new Map<string, number[]>();
  segs.forEach(([x1, y1, x2, y2], i) => {
    for (const [cx, cy] of [cell(x1, y1), cell(x2, y2)]) at.set(`${cx},${cy}`, [...(at.get(`${cx},${cy}`) ?? []), i]);
  });
  const near = (x: number, y: number): number[] => {
    const [cx, cy] = cell(x, y);
    const out: number[] = [];
    for (let j = -1; j <= 1; j++) for (let i = -1; i <= 1; i++) out.push(...(at.get(`${cx + i},${cy + j}`) ?? []));
    return out;
  };
  const same = (x1: number, y1: number, x2: number, y2: number) => Math.abs(x1 - x2) <= 2e-5 && Math.abs(y1 - y2) <= 2e-5;
  const used = new Set<number>();
  const loops: Loop[] = [];
  segs.forEach((s0, i0) => {
    if (used.has(i0)) return;
    used.add(i0);
    const loop: Loop = [[s0[0], s0[1]], [s0[2], s0[3]]];
    let [ex, ey] = [s0[2], s0[3]];
    let closed = false;
    for (let guard = 0; guard < segs.length; guard++) {
      const next = near(ex, ey).find(i => !used.has(i) && (same(segs[i][0], segs[i][1], ex, ey) || same(segs[i][2], segs[i][3], ex, ey)));
      if (next === undefined) break;
      used.add(next);
      const [x1, y1, x2, y2] = segs[next];
      [ex, ey] = same(x1, y1, ex, ey) ? [x2, y2] : [x1, y1];
      if (same(ex, ey, s0[0], s0[1])) { closed = true; break; }
      loop.push([ex, ey]);
    }
    if (closed && loop.length >= 3) loops.push(loop);
  });
  return loops.filter(l => Math.abs(area(l)) > 1e-10);
}

function area(l: Loop): number {
  let s = 0;
  for (let i = 0, j = l.length - 1; i < l.length; j = i++) s += (l[j][0] + l[i][0]) * (l[j][1] - l[i][1]);
  return s / 2;
}

/** Height of the model surface seen from above per plan point (null: nothing there) and its pixel grid. */
export interface HeightField {
  at(x: number, y: number): number | null;
  ppm: number;
  w: number;
  h: number;
  x0: number;
  y0: number;
  covered(i: number, j: number): boolean;
}

/**
 * Visible parts of the edges: sampled about every pixel; a sample is visible when no surface lies
 * more than `tol` above it within its 3 × 3 neighbourhood (an outline is not hidden by its own face).
 * Vertical edges collapse to points and are left out.
 */
export function visibleSegments(edges: Edge3[], field: HeightField): Seg2[] {
  const tol = Math.max(0.004, 2 / field.ppm);
  const step = 1 / field.ppm;
  const out: Seg2[] = [];
  const covered = (x: number, y: number, z: number): boolean => {
    let low = Infinity;
    for (let j = -1; j <= 1; j++) {
      for (let i = -1; i <= 1; i++) low = Math.min(low, field.at(x + i * step, y + j * step) ?? -Infinity);
    }
    return low > z + tol;
  };
  for (const [x1, y1, z1, x2, y2, z2, cls, pen, src] of edges) {
    const len = Math.hypot(x2 - x1, y2 - y1);
    if (len < 1e-6) continue;
    const n = Math.max(2, Math.ceil(len / step));
    let start: [number, number] | null = null;
    let last: [number, number] = [x1, y1];
    for (let k = 0; k <= n; k++) {
      const t = k / n;
      const x = x1 + (x2 - x1) * t, y = y1 + (y2 - y1) * t, z = z1 + (z2 - z1) * t;
      if (!covered(x, y, z)) {
        if (!start) start = [x, y];
        last = [x, y];
      } else if (start) {
        out.push([start[0], start[1], last[0], last[1], cls, pen, src]);
        start = null;
      }
    }
    if (start && (start[0] !== last[0] || start[1] !== last[1])) out.push([start[0], start[1], last[0], last[1], cls, pen, src]);
  }
  return out;
}

/** All edges projected (wire frame): no visibility test. */
export function wireSegments(edges: Edge3[]): Seg2[] {
  return edges.filter(([x1, y1, , x2, y2]) => Math.hypot(x2 - x1, y2 - y1) >= 1e-6).map(([x1, y1, , x2, y2, , cls, pen, src]) => [x1, y1, x2, y2, cls, pen, src]);
}

/**
 * View polygons (shading) with 2D attributes: outline of the pixels the model covers, traced along
 * pixel borders and simplified to about one pixel.
 */
export function footprintLoops(field: HeightField): Loop[] {
  return labelLoops(field, (i, j) => (field.covered(i, j) ? 1 : 0)).get(1) ?? [];
}

/**
 * Outlines of regions of equal label (0 = nothing) on the pixel grid of `grid`, in plan coordinates —
 * one pass over the grid: every pixel border between different labels is an edge of the region on
 * its left. Used for the view polygons per surface (3D attributes).
 */
export function labelLoops(grid: { w: number; h: number; x0: number; y0: number; ppm: number }, label: (i: number, j: number) => number): Map<number, Loop[]> {
  const { w, h } = grid;
  const at = (i: number, j: number) => (i >= 0 && j >= 0 && i < w && j < h ? label(i, j) : 0);
  const nexts = new Map<number, Map<string, [number, number][]>>();
  const add = (id: number, x1: number, y1: number, x2: number, y2: number) => {
    let next = nexts.get(id);
    if (!next) nexts.set(id, next = new Map());
    const k = `${x1},${y1}`;
    const list = next.get(k);
    if (list) list.push([x2, y2]);
    else next.set(k, [[x2, y2]]);
  };
  // pixel (i, j) spans x i…i+1, y j…j+1; edges run with the region on their left
  for (let j = 0; j < h; j++) {
    for (let i = 0; i < w; i++) {
      const id = at(i, j);
      if (!id) continue;
      if (at(i, j - 1) !== id) add(id, i, j, i + 1, j);
      if (at(i + 1, j) !== id) add(id, i + 1, j, i + 1, j + 1);
      if (at(i, j + 1) !== id) add(id, i + 1, j + 1, i, j + 1);
      if (at(i - 1, j) !== id) add(id, i, j + 1, i, j);
    }
  }
  const out = new Map<number, Loop[]>();
  for (const [id, next] of nexts) {
    const loops: Loop[] = [];
    for (const [start, targets] of next) {
      while (targets.length) {
        const [sx, sy] = start.split(',').map(Number);
        const pts: [number, number][] = [[sx, sy]];
        let cur = targets.pop()!;
        for (let guard = 0; (cur[0] !== sx || cur[1] !== sy) && guard < 1e7; guard++) {
          pts.push(cur);
          const list = next.get(`${cur[0]},${cur[1]}`);
          if (!list || !list.length) break;
          cur = list.pop()!;
        }
        if (pts.length >= 4) loops.push(simplify(pts, 1).map(([x, y]) => [grid.x0 + x / grid.ppm, grid.y0 + y / grid.ppm]));
      }
    }
    out.set(id, loops.filter(l => l.length >= 3));
  }
  return out;
}

/** Douglas–Peucker on a closed loop. */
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

/** 2D placement of a PROJECT2 (3 × 4 matrix of the 2D script at the call): plan point. */
export function place(m: number[], x: number, y: number): [number, number] {
  return [m[0] * x + m[1] * y + m[3], m[4] * x + m[5] * y + m[7]];
}
