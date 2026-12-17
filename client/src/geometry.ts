// Builds three.js geometry from scene bodies. Bodies come in GDL local coordinates
// plus a world matrix; the result is baked into world coordinates (needed for CSG).

import * as THREE from 'three';
import { textGeometry } from './text3d';
import type { Body, Mat34, Vec2 } from './types';

export function toMatrix4(m: Mat34): THREE.Matrix4 {
  return new THREE.Matrix4().set(
    m[0], m[1], m[2], m[3],
    m[4], m[5], m[6], m[7],
    m[8], m[9], m[10], m[11],
    0, 0, 0, 1,
  );
}

function shapeFromContours(contours: Vec2[][]): THREE.Shape | null {
  if (!contours.length) return null;
  const outer = contours[0].map(([x, y]) => new THREE.Vector2(x, y));
  if (THREE.ShapeUtils.isClockWise(outer)) outer.reverse();
  const shape = new THREE.Shape(outer);
  for (const c of contours.slice(1)) {
    const hole = c.map(([x, y]) => new THREE.Vector2(x, y));
    if (!THREE.ShapeUtils.isClockWise(hole)) hole.reverse();
    shape.holes.push(new THREE.Path(hole));
  }
  return shape;
}

/** Extrusion along an arbitrary vector d (PRISM: d = (0, 0, h); EXTRUDE: d = (dx, dy, dz)). */
function extrudeGeometry(contours: Vec2[][], d: [number, number, number]): THREE.BufferGeometry | null {
  const shape = shapeFromContours(contours);
  if (!shape) return null;
  const g = new THREE.ExtrudeGeometry(shape, { depth: 1, bevelEnabled: false, steps: 1 });
  // shear the unit extrusion onto d: (x, y, z) → (x + dx·z, y + dy·z, dz·z)
  g.applyMatrix4(new THREE.Matrix4().set(
    1, 0, d[0], 0,
    0, 1, d[1], 0,
    0, 0, d[2], 0,
    0, 0, 0, 1,
  ));
  if (d[2] < 0) flipWinding(g);
  return g;
}

function tubeGeometry(rings: number[][][], cross: Vec2[], caps: [boolean, boolean]): THREE.BufferGeometry | null {
  if (rings.length < 2) return null;
  const pos: number[] = [];
  const n = cross.length;
  const tri = (a: number[], b: number[], c: number[]) => pos.push(...a, ...b, ...c);
  for (let i = 0; i < rings.length - 1; i++) {
    for (let k = 0; k < n; k++) {
      const a = rings[i][k], b = rings[i][(k + 1) % n], c = rings[i + 1][(k + 1) % n], d = rings[i + 1][k];
      tri(a, c, b);
      tri(a, d, c);
    }
  }
  const capTris = THREE.ShapeUtils.triangulateShape(cross.map(([u, w]) => new THREE.Vector2(u, w)), []);
  const cap = (ring: number[][], flip: boolean) => {
    for (const [a, b, c] of capTris) {
      if (flip) tri(ring[a], ring[b], ring[c]);
      else tri(ring[a], ring[c], ring[b]);
    }
  };
  if (caps[0]) cap(rings[0], true);
  if (caps[1]) cap(rings[rings.length - 1], false);
  const g = new THREE.BufferGeometry();
  g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
  // orientation depends on the cross-section winding: make it outward
  if (signedVolume(g) < 0) flipWinding(g);
  return g;
}

function localGeometry(b: Body): THREE.BufferGeometry | null {
  switch (b.t) {
    case 'box': {
      const [a, bb, c] = b.size;
      if (!a || !bb || !c) return null;
      const g = new THREE.BoxGeometry(Math.abs(a), Math.abs(bb), Math.abs(c));
      g.translate(a / 2, bb / 2, c / 2);
      return g;
    }
    case 'cyl': {
      if (!b.h || (!b.r1 && !b.r2)) return null;
      const [bottom, top] = b.h > 0 ? [b.r1, b.r2] : [b.r2, b.r1];
      const g = new THREE.CylinderGeometry(Math.abs(top), Math.abs(bottom), Math.abs(b.h), Math.max(8, b.seg));
      g.rotateX(Math.PI / 2); // three: axis +Y → GDL: axis +Z
      g.translate(0, 0, b.h / 2);
      return g;
    }
    case 'sphere':
      return b.r ? new THREE.SphereGeometry(Math.abs(b.r), Math.max(12, b.seg), Math.max(8, b.seg / 2)) : null;
    case 'ellips': {
      if (!b.r || !b.h) return null;
      const g = new THREE.SphereGeometry(Math.abs(b.r), Math.max(12, b.seg), Math.max(6, b.seg / 3), 0, Math.PI * 2, 0, Math.PI / 2);
      g.rotateX(Math.PI / 2);
      g.scale(1, 1, b.h / b.r);
      return g;
    }
    case 'extrude':
      return extrudeGeometry(b.contours, b.d);
    case 'revolve': {
      const pts = b.profile.map(([x, y]) => new THREE.Vector2(Math.abs(y), x));
      if (pts.length < 2) return null;
      const alpha = Math.min(360, Math.abs(b.alpha)) || 360;
      const rad = (alpha * Math.PI) / 180;
      const g = new THREE.LatheGeometry(pts, Math.max(6, Math.round(b.seg * alpha / 360)), 0, rad);
      g.rotateZ(-Math.PI / 2); // lathe axis +Y → GDL x axis; the turn now runs from +z over −y
      // GDL: the profile lies in the x-y plane (angle 0 = +y) and turns towards +z by alpha, towards −z when alpha
      // is negative — as REVOLVE{2}… and REVOLVEDSHELL on the server. Matters for parts of a turn: two halves of
      // 180°, the second one mirrored (MULz −1), give a whole basin (KEUCO colorboards, compared with Archicad)
      g.rotateX(-Math.PI / 2 - (b.alpha < 0 ? rad : 0));
      return g;
    }
    case 'tube':
      return tubeGeometry(b.rings, b.cross, b.caps);
    case 'mesh': {
      if (b.pos.length < 9) return null;
      const g = new THREE.BufferGeometry();
      // open faces (PLANE, RECT …) get both sides; solids are made outward-facing
      const pos = b.closed ? b.pos : [...b.pos, ...reversed(b.pos)];
      g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
      if (b.closed && signedVolume(g) < 0) flipWinding(g);
      return g;
    }
    case 'text3d':
      return textGeometry(b);
    case 'picture': {
      const g = new THREE.PlaneGeometry(b.a, b.b);
      g.translate(b.a / 2, b.b / 2, 0);
      return g;
    }
    case 'lines':
    case 'csg':
      return null; // drawn separately (sceneBuilder)
  }
}

/** Geometry in world coordinates with outward-facing triangles, attributes: position + normal. */
export function worldGeometry(b: Body): THREE.BufferGeometry | null {
  let g = localGeometry(b);
  if (!g) return null;
  g = g.index ? g.toNonIndexed() : g;
  g.deleteAttribute('uv');
  if (b.mats && b.t === 'mesh' && b.triMat) triGroups(g, b.closed ? b.triMat : [...b.triMat, ...b.triMat]); // open faces are doubled
  else if (b.mats) faceGroups(g); // before the transformation: top/bottom refer to the local z axis
  const m = toMatrix4(b.m);
  g.applyMatrix4(m);
  if (m.determinant() < 0) flipWinding(g); // mirroring (MUL -1 …) turns the body inside out
  g.computeVertexNormals();
  return g;
}

export function flipWinding(g: THREE.BufferGeometry): void {
  const src = g.index ? g.toNonIndexed() : g;
  if (src !== g) {
    g.copy(src);
  }
  for (const name of Object.keys(g.attributes)) {
    const attr = g.getAttribute(name) as THREE.BufferAttribute;
    const size = attr.itemSize;
    const arr = attr.array as Float32Array;
    for (let i = 0; i + 2 < attr.count; i += 3) {
      for (let k = 0; k < size; k++) {
        const t = arr[(i + 1) * size + k];
        arr[(i + 1) * size + k] = arr[(i + 2) * size + k];
        arr[(i + 2) * size + k] = t;
      }
    }
    attr.needsUpdate = true;
  }
}

export function signedVolume(g: THREE.BufferGeometry): number {
  const p = g.getAttribute('position');
  let v = 0;
  const a = new THREE.Vector3(), b = new THREE.Vector3(), c = new THREE.Vector3();
  for (let i = 0; i + 2 < p.count; i += 3) {
    a.fromBufferAttribute(p, i);
    b.fromBufferAttribute(p, i + 1);
    c.fromBufferAttribute(p, i + 2);
    v += a.dot(b.clone().cross(c));
  }
  return v / 6;
}

/** triangles with reversed winding (back side of an open face) */
function reversed(pos: number[]): number[] {
  const out: number[] = [];
  for (let i = 0; i + 8 < pos.length; i += 9) {
    out.push(pos[i], pos[i + 1], pos[i + 2], pos[i + 6], pos[i + 7], pos[i + 8], pos[i + 3], pos[i + 4], pos[i + 5]);
  }
  return out;
}

/**
 * Material groups for CPRISM_ & co.: 0 top (normal up), 1 bottom (normal down), 2 sides.
 * Triangles are sorted into the three groups (non-indexed geometry).
 */
/** Material per triangle (index into the body's mats): triangles sorted by material, one group each. */
function triGroups(g: THREE.BufferGeometry, triMat: number[]): void {
  const count = g.getAttribute('position').count / 3;
  const order = [...Array(count).keys()].sort((a, b) => (triMat[a] ?? 0) - (triMat[b] ?? 0));
  for (const name of Object.keys(g.attributes)) {
    const attr = g.getAttribute(name) as THREE.BufferAttribute;
    const size = attr.itemSize;
    const src = attr.array as Float32Array;
    const out = new Float32Array(src.length);
    order.forEach((t, k) => out.set(src.subarray(t * 3 * size, (t + 1) * 3 * size), k * 3 * size));
    g.setAttribute(name, new THREE.BufferAttribute(out, size));
  }
  g.clearGroups();
  let start = 0;
  while (start < count) {
    const m = triMat[order[start]] ?? 0;
    let end = start;
    while (end < count && (triMat[order[end]] ?? 0) === m) end++;
    g.addGroup(start * 3, (end - start) * 3, m);
    start = end;
  }
}

function faceGroups(g: THREE.BufferGeometry): void {
  const pos = g.getAttribute('position') as THREE.BufferAttribute;
  const a = new THREE.Vector3(), b = new THREE.Vector3(), c = new THREE.Vector3(), n = new THREE.Vector3();
  const bins: number[][] = [[], [], []];
  for (let t = 0; t + 2 < pos.count; t += 3) {
    a.fromBufferAttribute(pos, t);
    b.fromBufferAttribute(pos, t + 1);
    c.fromBufferAttribute(pos, t + 2);
    n.subVectors(b, a).cross(c.clone().sub(a)).normalize();
    bins[n.z > 0.5 ? 0 : n.z < -0.5 ? 1 : 2].push(t);
  }
  const names = Object.keys(g.attributes);
  for (const name of names) {
    const attr = g.getAttribute(name) as THREE.BufferAttribute;
    const size = attr.itemSize;
    const src = attr.array as Float32Array;
    const out = new Float32Array(src.length);
    let o = 0;
    for (const bin of bins) {
      for (const t of bin) {
        out.set(src.subarray(t * size, (t + 3) * size), o);
        o += 3 * size;
      }
    }
    g.setAttribute(name, new THREE.BufferAttribute(out, size));
  }
  g.clearGroups();
  let start = 0;
  bins.forEach((bin, i) => {
    if (bin.length) g.addGroup(start, bin.length * 3, i);
    start += bin.length * 3;
  });
}
