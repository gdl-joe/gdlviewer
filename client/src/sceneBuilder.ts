// Turns a server scene into a three.js group: meshes per body, boolean cuts
// (CUTPLANE / CUTPOLY) via three-bvh-csg, and edge lines.

import * as THREE from 'three';
import { Brush, Evaluator, INTERSECTION, SUBTRACTION } from 'three-bvh-csg';
import { flipWinding, signedVolume, toMatrix4, worldGeometry } from './geometry';
import { creaseEdges } from './projection';
import { sweepBrush } from './sweep';
import type { Body, Cut, Scene, Vec2 } from './types';

export interface BuildStats {
  bodies: number;
  skipped: number;
  cutBodies: number;
  cutFailures: number;
  ms: number;
}

/**
 * opts.markSections (PROJECT2): faces made by cuts that count as cut polygons get a marked material
 * copy (userData.sectionFace) — the projection tells cut faces from view faces by it.
 */
export function buildScene(scene: Scene, opts: { cuts?: boolean; imageUrl?: (name: string) => string; markSections?: boolean } = {}): { group: THREE.Group; stats: BuildStats } {
  const t0 = performance.now();
  const group = new THREE.Group();
  const solids = new THREE.Group();
  const edges = new THREE.Group();
  solids.name = 'solids';
  edges.name = 'edges';
  group.add(solids, edges);

  const materials = new Map<string, THREE.MeshStandardMaterial>();
  const materialFor = (key: string): THREE.MeshStandardMaterial => {
    let mat = materials.get(key);
    if (!mat) {
      const a = scene.materials?.[key];
      mat = new THREE.MeshStandardMaterial({
        // Archicad RGB values are sRGB
        color: a ? new THREE.Color().setRGB(a.color[0], a.color[1], a.color[2], THREE.SRGBColorSpace) : new THREE.Color(0xbfbfbf),
        roughness: 0.9,
        metalness: 0.0,
        side: THREE.DoubleSide,
        polygonOffset: true,
        polygonOffsetFactor: 1,
        polygonOffsetUnits: 1,
      });
      const texUrl = a?.texture?.url ?? (a?.texture?.image && opts.imageUrl ? opts.imageUrl(a.texture.image) : null);
      if (a?.texture && texUrl) {
        // texture replaces the surface colour; UVs are in metres (box mapping), one tile = texture size
        const tex = textureLoader.load(texUrl);
        tex.colorSpace = THREE.SRGBColorSpace;
        tex.wrapS = tex.wrapT = THREE.RepeatWrapping;
        tex.repeat.set(1 / (a.texture.size[0] || 1), 1 / (a.texture.size[1] || 1));
        tex.rotation = THREE.MathUtils.degToRad(a.texture.rotation || 0);
        mat.map = tex;
        mat.color.set(0xffffff);
      }
      // reflections from Archicad's specular (how much) and shine (how sharp): matte surfaces mirror nothing and
      // look as before; mirror-like ones with little own colour (chrome, mirror glass) as metal
      const specular = a?.specular ?? 0;
      if (specular > 0) {
        const gloss = Math.sqrt(a?.shine ?? 0);
        mat.roughness = THREE.MathUtils.clamp(0.9 - 0.95 * gloss, 0.05, 0.9);
        mat.envMapIntensity = specular * (0.6 + 1.4 * gloss);
        if (specular >= 0.9 && (a?.diffuse ?? 0.7) <= 0.35) mat.metalness = 0.85;
      } else {
        mat.envMapIntensity = 0;
      }
      if (a && a.opacity < 1 && specular > 0) {
        // glossy and transparent (glass): the blending weakens the reflection with the opacity (31 % for clear glass)
        // — stronger reflection to make up for it, so the pane stays visible as glass
        mat.transparent = true;
        mat.opacity = a.opacity;
        mat.depthWrite = false;
        mat.envMapIntensity = Math.min(4, mat.envMapIntensity / Math.max(a.opacity, 0.25));
      } else if (a && a.opacity < 1) {
        mat.transparent = true;
        mat.opacity = a.opacity;
        mat.depthWrite = false;
      }
      mat.name = a?.name ?? key;
      // Archicad surface colour (a texture turns the material colour white) — PROJECT2 view polygons
      mat.userData.surfaceColor = `#${new THREE.Color().setRGB(...(a?.color ?? [0.75, 0.75, 0.75]) as [number, number, number], THREE.SRGBColorSpace).getHexString()}`;
      materials.set(key, mat);
    }
    return mat;
  };
  const edgeMat = new THREE.LineBasicMaterial({ color: 0x2a2a2a });
  const stats: BuildStats = { bodies: 0, skipped: 0, cutBodies: 0, cutFailures: 0, ms: 0 };

  // world geometries first, so the cutters can be sized to the model
  const geoms = scene.bodies.map(b => {
    try {
      return worldGeometry(b);
    } catch {
      return null;
    }
  });
  const box = new THREE.Box3();
  for (const g of geoms) {
    if (g) {
      g.computeBoundingBox();
      box.union(g.boundingBox!);
    }
  }
  // the operands of group operations count too (a model can consist of one group result only)
  const growByOperands = (b: Body): void => {
    if (b.t !== 'csg') return;
    for (const x of [...b.a, ...b.b]) {
      if (x.t === 'csg') {
        growByOperands(x);
        continue;
      }
      try {
        const g = worldGeometry(x);
        if (g) {
          g.computeBoundingBox();
          box.union(g.boundingBox!);
          g.dispose();
        }
      } catch { /* not drawable */ }
    }
  };
  scene.bodies.forEach(growByOperands);
  // cutters sit at the cut's own point (CUTPLANE at the origin …) and must reach every body from there, also bodies
  // far from the origin (reference run 12, PROJECT2{4} slices of blocks at x = 10 … 12.8 were not cut before)
  const far = box.isEmpty() ? 0 : Math.max(box.min.length(), box.max.length());
  const size = box.isEmpty() ? 10 : box.getSize(new THREE.Vector3()).length() * 3 + far * 4 + 1;
  const cutters = new Map<number | string, Brush>();
  const evaluator = new Evaluator();
  evaluator.attributes = ['position', 'normal'];
  evaluator.useGroups = true; // cut faces keep the cutter's material (Archicad: MATERIAL before CUTPOLY)
  // three-bvh-csg 0.0.18: merging groups of a shared material crashes ("groupIndices[…] undefined") when the
  // second operand adds no triangles (a cut lying exactly on a face) — the groups are merged in tidyGroups
  (evaluator as Evaluator & { consolidateGroups: boolean }).consolidateGroups = false;

  /**
   * GROUP operations (ADDGROUP / SUBGROUP / ISECTGROUP) as lists of bodies — the bodies of a group are
   * not merged first (merging touching parts, e.g. the sectors of a roof layer, makes slivers):
   * add = both lists, sub = every body of A minus every body of B, isect = every A ∩ every B.
   * Cut faces keep the second operand's material.
   */
  const bounds = (x: Brush) => {
    x.geometry.computeBoundingBox();
    return x.geometry.boundingBox!;
  };
  const csgBrushes = (b: Body): Brush[] => {
    if (b.t === 'csg') {
      const A = b.a.flatMap(csgBrushes), B = b.b.flatMap(csgBrushes);
      if (b.op === 'add') return [...A, ...B];
      if (b.op === 'sweep') return A.map(x => sweepBrush(x, b.v ?? [0, 0, 0], b.method ?? 0));
      if (b.op === 'sub') {
        return A.map(a => B.reduce((r, x) => (bounds(r).intersectsBox(bounds(x)) ? tidyGroups(evaluator.evaluate(r, x, SUBTRACTION)) : r), a))
          .filter(r => r.geometry.getAttribute('position')?.count);
      }
      return A.flatMap(a => B.filter(x => bounds(a).intersectsBox(bounds(x))).map(x => tidyGroups(evaluator.evaluate(a, x, INTERSECTION))))
        .filter(r => r.geometry.getAttribute('position')?.count);
    }
    const g = worldGeometry(b);
    if (!g) return [];
    // single material: no groups (ExtrudeGeometry keeps cap/side groups); CPRISM_ & co.: top/bottom/side
    if (!b.mats) g.clearGroups();
    const brush = new Brush(g, b.mats ? b.mats.map(materialFor) : materialFor(b.mat));
    brush.updateMatrixWorld();
    // cuts inside the group (CUTPLANE … within GROUP … ENDGROUP) act on the operand itself
    return [opts.cuts !== false && b.cuts && b.cuts.length ? applyCuts(brush, b.cuts) : brush];
  };
  const cutterFor = (id: number, own: THREE.Material | THREE.Material[]): Brush => {
    // mat '*' (PROJECT2{4} cut planes): the cut face takes the material of the body
    const ownMat = Array.isArray(own) ? own[0] : own;
    const key = scene.cuts[id].mat === '*' ? `${id}|${ownMat?.uuid}` : id;
    let cutter = cutters.get(key);
    if (!cutter) {
      // one material: no face groups (BoxGeometry has six, pointing to materials that do not exist)
      const g = cutterGeometry(scene.cuts[id], size);
      g.clearGroups();
      let mat: THREE.Material = scene.cuts[id].mat === '*' && ownMat ? ownMat : materialFor(scene.cuts[id].mat);
      if (opts.markSections && scene.cuts[id].section !== false) {
        mat = mat.clone();
        mat.userData.sectionFace = true;
      } else if (mat.userData.sectionFace) {
        // the body material may come from an earlier cut face
        mat = mat.clone();
        mat.userData.sectionFace = false;
      }
      cutter = new Brush(g, mat);
      cutter.updateMatrixWorld();
      cutters.set(key, cutter);
    }
    return cutter;
  };
  const applyCuts = (brush: Brush, ids: number[]): Brush => {
    let r = brush;
    for (const id of ids) {
      // completely cut away: stop — the CSG library cannot take an empty brush as input (it throws,
      // and the body would then be drawn uncut, e.g. roof purlins above the cut plane)
      if (!r.geometry.getAttribute('position')?.count) return r;
      r = tidyGroups(evaluator.evaluate(r, cutterFor(id, r.material), scene.cuts[id].op === 'isect' ? INTERSECTION : SUBTRACTION));
    }
    return r;
  };

  scene.bodies.forEach((b, i) => {
    // 3D lines (LIN_): always visible, in the pen colour
    if (b.t === 'lines') {
      const g = new THREE.BufferGeometry();
      g.setAttribute('position', new THREE.Float32BufferAttribute(b.pos, 3));
      g.applyMatrix4(toMatrix4(b.m));
      solids.add(new THREE.LineSegments(g, new THREE.LineBasicMaterial({ color: b.color })));
      stats.bodies++;
      return;
    }
    // PICTURE: image on a rectangle, both sides (Archicad: only shaded/rendered views)
    if (b.t === 'picture') {
      const g = new THREE.PlaneGeometry(b.a, b.b);
      g.translate(b.a / 2, b.b / 2, 0);
      g.applyMatrix4(toMatrix4(b.m));
      const mat = new THREE.MeshStandardMaterial({ side: THREE.DoubleSide, roughness: 0.9, metalness: 0, transparent: true, alphaTest: 0.01, envMapIntensity: 0 });
      mat.color.copy(materialFor(b.mat).color);
      if (opts.imageUrl) {
        textureLoader.load(opts.imageUrl(b.image), tex => {
          tex.colorSpace = THREE.SRGBColorSpace;
          mat.map = tex;
          mat.color.set(0xffffff);
          mat.needsUpdate = true;
        });
      }
      const mesh = new THREE.Mesh(g, mat);
      mesh.userData.src = b.src;
      mesh.userData.pen = b.pen; // PROJECT2 with 3D attributes: line pen of the body
      if (b.wall) mesh.userData.wall = true; // wall around a door/window (switchable)
      solids.add(mesh);
      stats.bodies++;
      return;
    }
    if (b.t === 'csg') {
      try {
        let parts = csgBrushes(b);
        // cuts active when the group result was placed (CUTPLANE … PLACEGROUP … CUTEND)
        if (opts.cuts !== false && b.cuts && b.cuts.length) {
          stats.cutBodies++;
          parts = parts.map(r => applyCuts(r, b.cuts!));
        }
        const cut = cutKey(b);
        for (const r of parts) {
          if (!r.geometry.getAttribute('position')?.count) continue;
          boxUV(r.geometry);
          const mesh = new THREE.Mesh(r.geometry, r.material);
          mesh.userData.src = b.src;
      mesh.userData.pen = b.pen; // PROJECT2 with 3D attributes: line pen of the body
      if (b.wall) mesh.userData.wall = true; // wall around a door/window (switchable)
          if (cut) mesh.userData.cutMaterial = materialFor(cut); // live sections (section.ts)
          solids.add(mesh);
          edges.add(wallFlag(new THREE.LineSegments(creaseEdges(r.geometry, 25), edgeMat), b.wall));
          stats.bodies++;
        }
      } catch {
        stats.cutFailures++;
      }
      return;
    }
    let geometry = geoms[i];
    if (!geometry) {
      stats.skipped++;
      return;
    }
    let material: THREE.Material | THREE.Material[] = b.mats ? b.mats.map(materialFor) : materialFor(b.mat);
    if (opts.cuts !== false && b.cuts && b.cuts.length) {
      stats.cutBodies++;
      try {
        if (!b.mats) geometry.clearGroups(); // single material (ExtrudeGeometry keeps cap/side groups)
        let result = new Brush(geometry, material);
        result.updateMatrixWorld();
        result = applyCuts(result, b.cuts);
        geometry = result.geometry;
        material = result.material;
      } catch {
        stats.cutFailures++;
      }
    }
    if (!geometry.getAttribute('position')?.count) {
      return; // completely cut away
    }
    boxUV(geometry);
    const mesh = new THREE.Mesh(geometry, material);
    mesh.userData.src = b.src;
      mesh.userData.pen = b.pen; // PROJECT2 with 3D attributes: line pen of the body
      if (b.wall) mesh.userData.wall = true; // wall around a door/window (switchable)
    if (b.cut) mesh.userData.cutMaterial = materialFor(b.cut); // live sections (section.ts)
    solids.add(mesh);
    // traced letter outlines (3D TEXT): only the sharp corners, not every small step of a curve
    const wasCut = opts.cuts !== false && !!b.cuts?.length;
    const edgeGeometry = b.t === 'tube' && b.lateral ? tubeEdges(geometry, b.rings, b.lateral, wasCut)
      // cut bodies have T-junctions (CSG): edges per carrier line
      : wasCut ? creaseEdges(geometry, 25) : new THREE.EdgesGeometry(geometry, b.t === 'text3d' ? 50 : 25);
    edges.add(wallFlag(new THREE.LineSegments(edgeGeometry, edgeMat), b.wall));
    stats.bodies++;
  });

  stats.ms = Math.round(performance.now() - t0);
  return { group, stats };
}

const textureLoader = new THREE.TextureLoader();

/**
 * Material groups of a CSG result without empty groups and with a compact material list.
 * three-bvh-csg fails ("groupIndices[…] undefined") when such a result is cut again — e.g. after a
 * cut whose plane lies exactly on a face (e.g. rough opening tolerances of 0).
 */
function tidyGroups(b: Brush): Brush {
  // the evaluator can return indexed geometry, which it cannot take as input again: flatten it
  if (b.geometry.index) {
    const flat = b.geometry.toNonIndexed();
    b.geometry.dispose();
    b.geometry = flat;
  }
  const g = b.geometry;
  const count = (g.index ?? g.getAttribute('position')).count;
  const mats = Array.isArray(b.material) ? b.material : [b.material];
  const groups = g.groups.filter(gr => gr.count > 0);
  if (!groups.length) groups.push({ start: 0, count, materialIndex: 0 });
  // one slot per material object (the same material can come from both operands)
  const used: THREE.Material[] = [];
  g.clearGroups();
  for (const gr of groups) {
    const mat = mats[gr.materialIndex ?? 0] ?? mats[0];
    let slot = used.indexOf(mat);
    if (slot < 0) {
      slot = used.length;
      used.push(mat);
    }
    g.addGroup(gr.start, gr.count, slot);
  }
  b.material = used;
  return b;
}

/** Cut surface of a body (building material); for a group operation the first one of its first operand. */
function cutKey(b: Body): string | undefined {
  if (b.t !== 'csg') return b.cut;
  for (const x of b.a) {
    const k = cutKey(x);
    if (k) return k;
  }
  return undefined;
}

/**
 * Box mapping in world metres: each triangle is projected along its dominant normal axis.
 * (Archicad maps body textures relative to the object; good enough for the preview.)
 */
function boxUV(g: THREE.BufferGeometry): void {
  const pos = g.getAttribute('position');
  const uv = new Float32Array(pos.count * 2);
  const a = new THREE.Vector3(), b = new THREE.Vector3(), c = new THREE.Vector3(), n = new THREE.Vector3();
  for (let i = 0; i + 2 < pos.count; i += 3) {
    a.fromBufferAttribute(pos, i);
    b.fromBufferAttribute(pos, i + 1);
    c.fromBufferAttribute(pos, i + 2);
    n.subVectors(b, a).cross(c.clone().sub(a));
    const ax = Math.abs(n.x), ay = Math.abs(n.y), az = Math.abs(n.z);
    for (let k = 0; k < 3; k++) {
      const p = k === 0 ? a : k === 1 ? b : c;
      const [u, v] = az >= ax && az >= ay ? [p.x, p.y] : ax >= ay ? [p.y, p.z] : [p.x, p.z];
      uv[(i + k) * 2] = u;
      uv[(i + k) * 2 + 1] = v;
    }
  }
  g.setAttribute('uv', new THREE.BufferAttribute(uv, 2));
}

/** A closed volume covering the removed side of a cut. */
function cutterGeometry(cut: Cut, size: number): THREE.BufferGeometry {
  if (cut.t === 'plane') {
    const n = new THREE.Vector3(...cut.normal).normalize();
    const g = new THREE.BoxGeometry(size, size, size);
    g.translate(0, 0, size / 2); // box lies on the plane z = 0, on the +z side
    g.applyQuaternion(new THREE.Quaternion().setFromUnitVectors(new THREE.Vector3(0, 0, 1), n));
    g.translate(...cut.point);
    return g.toNonIndexed().deleteAttribute('uv');
  }
  if (cut.t === 'loft') return loftCutter(cut, size);
  if (cut.t === 'shape') {
    // U: 0 ≤ x ≤ X, L: x ≥ 0, X = 0: whole upper half space; always z ≥ 0, y unbounded
    const x0 = cut.x === 0 ? -size : 0;
    const x1 = cut.x > 0 ? cut.x : size;
    const g = new THREE.BoxGeometry(x1 - x0, 2 * size, size);
    g.translate((x0 + x1) / 2, 0, size / 2);
    g.applyMatrix4(toMatrix4(cut.m));
    const out = g.toNonIndexed();
    out.deleteAttribute('uv');
    if (signedVolume(out) < 0) flipWinding(out);
    out.computeVertexNormals();
    return out;
  }
  // CUTPOLY: prism along dir through the whole model (both directions)
  const pts = cut.pts.map(([x, y]: Vec2) => new THREE.Vector2(x, y));
  if (THREE.ShapeUtils.isClockWise(pts)) pts.reverse();
  const g = new THREE.ExtrudeGeometry(new THREE.Shape(pts), { depth: 2 * size, bevelEnabled: false, steps: 1 });
  g.translate(0, 0, -size);
  const d = new THREE.Vector3(...cut.dir).normalize();
  g.applyMatrix4(new THREE.Matrix4().set(
    1, 0, d.x, 0,
    0, 1, d.y, 0,
    0, 0, d.z, 0,
    0, 0, 0, 1,
  ));
  const m = toMatrix4(cut.m);
  g.applyMatrix4(m);
  const out = g.toNonIndexed();
  out.deleteAttribute('uv');
  if (d.z * m.determinant() < 0) flipWinding(out); // keep the cutter outward-facing
  out.computeVertexNormals();
  return out;
}

/** CUTPOLYA / CUTFORM volume between the parameters s0 and s1 (null = beyond the model); holes allowed. */
function loftCutter(cut: Extract<Cut, { t: 'loft' }>, size: number): THREE.BufferGeometry {
  // outline counter-clockwise, holes clockwise: then all side walls face the same way
  const contours = cut.contours
    .map(c => c.map(([x, y]) => new THREE.Vector2(x, y)))
    .filter(c => c.length >= 3)
    .map((c, i) => (THREE.ShapeUtils.isClockWise(c) === (i === 0) ? c.reverse() : c));
  if (!contours.length) return new THREE.BufferGeometry();
  const d = new THREE.Vector3(...cut.dir);
  let at: (p: THREE.Vector2, s: number) => THREE.Vector3;
  let far: number;
  const all = contours.flat();
  if (cut.kind === 'prism') {
    const n = d.lengthSq() > 0 ? d.clone().normalize() : new THREE.Vector3(0, 0, 1);
    at = (p, s) => new THREE.Vector3(p.x, p.y, 0).addScaledVector(n, s);
    far = size;
  } else {
    // apex (pyramid) or the ridge point with the same y (wedge); s = 1 in the x-y plane
    const apex = (p: THREE.Vector2) => (cut.kind === 'pyramid' ? d.clone() : new THREE.Vector3(d.x, p.y, d.z));
    at = (p, s) => { const a = apex(p); return a.clone().add(new THREE.Vector3(p.x, p.y, 0).sub(a).multiplyScalar(s)); };
    const minDist = Math.min(...all.map(p => new THREE.Vector3(p.x, p.y, 0).distanceTo(apex(p))));
    far = 1 + size / Math.max(minDist, 1e-3);
  }
  const lo = Math.max(cut.s0 ?? -Infinity, cut.kind === 'prism' ? -far : 1e-4);
  const hi = cut.s1 ?? far;
  const pos: number[] = [];
  const tri = (a: THREE.Vector3, b: THREE.Vector3, c: THREE.Vector3) => pos.push(a.x, a.y, a.z, b.x, b.y, b.z, c.x, c.y, c.z);
  for (const c of contours) {
    const r0 = c.map(p => at(p, lo)), r1 = c.map(p => at(p, hi));
    for (let i = 0; i < c.length; i++) {
      const j = (i + 1) % c.length;
      tri(r0[i], r0[j], r1[j]);
      tri(r0[i], r1[j], r1[i]);
    }
  }
  const ring0 = all.map(p => at(p, lo)), ring1 = all.map(p => at(p, hi));
  for (const [a, b, c] of THREE.ShapeUtils.triangulateShape(contours[0], contours.slice(1))) {
    tri(ring0[a], ring0[c], ring0[b]);
    tri(ring1[a], ring1[b], ring1[c]);
  }
  const g = new THREE.BufferGeometry();
  g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
  g.applyMatrix4(toMatrix4(cut.m));
  if (signedVolume(g) < 0) flipWinding(g);
  g.computeVertexNormals();
  return g;
}

/** Edges of the wall around a door/window switch with the wall. */
function wallFlag<T extends THREE.Object3D>(o: T, wall: boolean | undefined): T {
  if (wall) o.userData.wall = true;
  return o;
}

/**
 * Edges of a TUBE: the side edges along the tube follow the status of their cross-section point (0/2 visible,
 * 1 hidden, none inside an arc — selfGDL TUBE), all other edges the crease angle as for every body. A cut tube
 * keeps only the pieces of the side lines that are still edges of its geometry.
 */
function tubeEdges(geometry: THREE.BufferGeometry, rings: number[][][], lateral: boolean[], cut: boolean): THREE.BufferGeometry {
  const n = lateral.length;
  const lines: { a: THREE.Vector3; b: THREE.Vector3; k: number }[] = [];
  for (let i = 0; i + 1 < rings.length; i++) {
    for (let k = 0; k < n && k < rings[i].length; k++) {
      lines.push({ a: new THREE.Vector3(...rings[i][k]), b: new THREE.Vector3(...rings[i + 1][k]), k });
    }
  }
  geometry.computeBoundingBox();
  const size = geometry.boundingBox ? geometry.boundingBox.getSize(new THREE.Vector3()).length() : 1;
  const tol = 1e-6 + size * 1e-5;
  const seg = new THREE.Line3();
  const tmp = new THREE.Vector3();
  const on = (p: THREE.Vector3, l: { a: THREE.Vector3; b: THREE.Vector3 }) => {
    seg.set(l.a, l.b);
    return seg.closestPointToPoint(p, true, tmp).distanceTo(p) < tol;
  };
  // the side line both points lie on, -1 if none
  const sideOf = (p: THREE.Vector3, q: THREE.Vector3): number => {
    for (const l of lines) if (on(p, l) && on(q, l)) return l.k;
    return -1;
  };
  const out: number[] = [];
  const base = (cut ? creaseEdges(geometry, 25) : new THREE.EdgesGeometry(geometry, 25)).getAttribute('position');
  const p = new THREE.Vector3(), q = new THREE.Vector3();
  for (let i = 0; i + 1 < base.count; i += 2) {
    p.fromBufferAttribute(base, i);
    q.fromBufferAttribute(base, i + 1);
    if (sideOf(p, q) < 0) out.push(p.x, p.y, p.z, q.x, q.y, q.z);
  }
  if (!cut) {
    for (const l of lines) if (lateral[l.k]) out.push(l.a.x, l.a.y, l.a.z, l.b.x, l.b.y, l.b.z);
  } else {
    // triangle edges that lie on a visible side line (each once)
    const pos = geometry.getAttribute('position');
    const index = geometry.getIndex();
    const count = index ? index.count : pos.count;
    if (count * lines.length <= 4e6) {
      const seen = new Set<string>();
      const key = (v: THREE.Vector3) => `${v.x.toFixed(6)},${v.y.toFixed(6)},${v.z.toFixed(6)}`;
      for (let t = 0; t + 2 < count; t += 3) {
        for (let e = 0; e < 3; e++) {
          p.fromBufferAttribute(pos, index ? index.getX(t + e) : t + e);
          q.fromBufferAttribute(pos, index ? index.getX(t + ((e + 1) % 3)) : t + ((e + 1) % 3));
          const kp = key(p), kq = key(q);
          const id = kp < kq ? kp + '|' + kq : kq + '|' + kp;
          if (seen.has(id)) continue;
          seen.add(id);
          const k = sideOf(p, q);
          if (k >= 0 && lateral[k]) out.push(p.x, p.y, p.z, q.x, q.y, q.z);
        }
      }
    }
  }
  const g = new THREE.BufferGeometry();
  g.setAttribute('position', new THREE.Float32BufferAttribute(out, 3));
  return g;
}

