// SWEEPGROUP: a body swept along a vector (measured in Archicad 27, Lauf 11). Faces looking along the vector
// move to its end, the others stay; every silhouette edge (between a moving and a staying face) becomes a
// band along the vector. method 1 ({3}+): the swept end is flat — a plane square to the vector through the
// farthest point of the moved body; the silhouette runs up to it (Archicad: sphere r 0.3 swept by 1 → flat
// disc at 1.3). Exact for bodies that a line along the vector meets in one piece (spheres, boxes, most
// group results); other bodies get overlapping faces instead of a clean outline.

import * as THREE from 'three';
import { Brush } from 'three-bvh-csg';

export function sweepBrush(src: Brush, vec: [number, number, number], method: number): Brush {
  const v = new THREE.Vector3(...vec);
  const len = v.length();
  if (len < 1e-12) return src;
  const dir = v.clone().divideScalar(len);
  const g = src.geometry.index ? src.geometry.toNonIndexed() : src.geometry;
  const pos = g.getAttribute('position');
  const nor = g.getAttribute('normal');
  const tris = pos.count / 3;
  const matOf = new Int32Array(tris);
  for (const gr of g.groups) {
    for (let t = gr.start / 3; t < (gr.start + gr.count) / 3; t++) matOf[t] = gr.materialIndex ?? 0;
  }
  const P = (i: number) => new THREE.Vector3(pos.getX(i), pos.getY(i), pos.getZ(i));
  const N = (i: number) => (nor ? new THREE.Vector3(nor.getX(i), nor.getY(i), nor.getZ(i)) : null);
  const key = (p: THREE.Vector3) => `${Math.round(p.x * 1e6)},${Math.round(p.y * 1e6)},${Math.round(p.z * 1e6)}`;

  // flat end: plane square to the vector through the farthest point of the moved body
  let far = -Infinity;
  for (let i = 0; i < pos.count; i++) far = Math.max(far, P(i).dot(dir));
  far += len;
  const toEnd = (p: THREE.Vector3) => p.clone().addScaledVector(dir, far - p.dot(dir));
  const moved = (p: THREE.Vector3) => (method === 1 ? toEnd(p) : p.clone().add(v));

  const front: boolean[] = [];
  const skip: boolean[] = []; // triangles without area (poles of a sphere): no face, no edges
  const edges = new Map<string, boolean>(); // directed edge a→b → face moves
  for (let t = 0; t < tris; t++) {
    const [a, b, c] = [P(3 * t), P(3 * t + 1), P(3 * t + 2)];
    const n = b.clone().sub(a).cross(c.clone().sub(a));
    skip[t] = key(a) === key(b) || key(b) === key(c) || key(c) === key(a);
    if (skip[t]) continue;
    front[t] = n.dot(dir) > 1e-12 * n.length();
    for (const [p, q] of [[a, b], [b, c], [c, a]]) edges.set(`${key(p)}|${key(q)}`, front[t]);
  }

  const out = new Map<number, { p: number[]; n: number[] }>();
  const push = (mat: number, pts: THREE.Vector3[], normals: (THREE.Vector3 | null)[]) => {
    let o = out.get(mat);
    if (!o) out.set(mat, (o = { p: [], n: [] }));
    const flat = pts[1].clone().sub(pts[0]).cross(pts[2].clone().sub(pts[0])).normalize();
    pts.forEach((p, i) => {
      o!.p.push(p.x, p.y, p.z);
      const n = normals[i] ?? flat;
      o!.n.push(n.x, n.y, n.z);
    });
  };
  const capEdges: [THREE.Vector3, THREE.Vector3][] = [];
  for (let t = 0; t < tris; t++) {
    if (skip[t]) continue;
    const idx = [3 * t, 3 * t + 1, 3 * t + 2];
    const pts = idx.map(P);
    const ns = idx.map(N);
    if (!front[t]) {
      push(matOf[t], pts, ns);
    } else if (method !== 1) {
      push(matOf[t], pts.map(p => p.clone().add(v)), ns);
    }
    if (!front[t]) continue;
    for (const [i, j] of [[0, 1], [1, 2], [2, 0]]) {
      const a = pts[i];
      const b = pts[j];
      const back = edges.get(`${key(b)}|${key(a)}`);
      if (back === true) continue; // inner edge of the moving part
      const a2 = moved(a);
      const b2 = moved(b);
      push(matOf[t], [a, b, b2], [null, null, null]);
      push(matOf[t], [a, b2, a2], [null, null, null]);
      if (method === 1) capEdges.push([a2, b2]); // the end face runs a2 → b2 (the band b2 → a2)
    }
  }
  if (method === 1) cap(capEdges, dir, matOf[0] ?? 0, push);

  const geo = new THREE.BufferGeometry();
  const p: number[] = [];
  const n: number[] = [];
  for (const [mat, o] of [...out.entries()].sort((x, y) => x[0] - y[0])) {
    geo.addGroup(p.length / 3, o.p.length / 3, mat);
    p.push(...o.p);
    n.push(...o.n);
  }
  geo.setAttribute('position', new THREE.Float32BufferAttribute(p, 3));
  geo.setAttribute('normal', new THREE.Float32BufferAttribute(n, 3));
  if (!Array.isArray(src.material)) geo.clearGroups();
  const brush = new Brush(geo, src.material);
  brush.updateMatrixWorld();
  return brush;
}

/** Flat end face(s) from the silhouette edges on the end plane: chained into loops, triangulated in the plane. */
function cap(edges: [THREE.Vector3, THREE.Vector3][], dir: THREE.Vector3, mat: number,
  push: (mat: number, pts: THREE.Vector3[], normals: (THREE.Vector3 | null)[]) => void): void {
  const key = (p: THREE.Vector3) => `${Math.round(p.x * 1e6)},${Math.round(p.y * 1e6)},${Math.round(p.z * 1e6)}`;
  const next = new Map<string, [THREE.Vector3, THREE.Vector3]>();
  for (const e of edges) next.set(key(e[0]), e);
  const u = Math.abs(dir.x) < 0.9 ? new THREE.Vector3(1, 0, 0) : new THREE.Vector3(0, 1, 0);
  const ax = u.clone().sub(dir.clone().multiplyScalar(u.dot(dir))).normalize();
  const ay = dir.clone().cross(ax);
  const used = new Set<string>();
  for (const e of edges) {
    if (used.has(key(e[0]))) continue;
    const loop: THREE.Vector3[] = [];
    let cur: [THREE.Vector3, THREE.Vector3] | undefined = e;
    while (cur && !used.has(key(cur[0]))) {
      used.add(key(cur[0]));
      loop.push(cur[0]);
      cur = next.get(key(cur[1]));
    }
    if (loop.length < 3) continue;
    const flat = loop.map(p => new THREE.Vector2(p.dot(ax), p.dot(ay)));
    for (const [i, j, k] of THREE.ShapeUtils.triangulateShape(flat, [])) {
      const t = [loop[i], loop[j], loop[k]];
      const n = t[1].clone().sub(t[0]).cross(t[2].clone().sub(t[0]));
      push(mat, n.dot(dir) >= 0 ? t : [t[0], t[2], t[1]], [dir, dir, dir]);
    }
  }
}
