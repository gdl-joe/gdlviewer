// Live sections in the 3D view: a horizontal and a vertical cutting plane (clipping planes),
// cut surfaces filled with the stencil technique of three.js' "webgl_clipping_stencil" example:
// per plane, back faces increment and front faces decrement the stencil; where it stays ≠ 0 the
// solid is cut open and a cap plane is drawn.
//
// The caps show the 3D surface of the cut body's building material (colour and texture, like
// Archicad's 3D cutaway); without building material the body's own surface. Bodies are grouped
// by that surface; each group gets its own stencil pass and cap.

import * as THREE from 'three';

export interface SectionSettings {
  horizontal: { on: boolean; height: number; flip: boolean };   // height 0…1 of the model's z range
  vertical: { on: boolean; angle: number; pos: number; flip: boolean }; // angle °, pos 0…1 across the model
}

export const SECTION_DEFAULT: SectionSettings = {
  horizontal: { on: false, height: 0.5, flip: false },
  vertical: { on: false, angle: 0, pos: 0.5, flip: false },
};

/** A draggable cutting plane: where its handle sits and along which direction it moves. */
export interface SectionHandle {
  kind: 'horizontal' | 'vertical';
  point: THREE.Vector3;
  normal: THREE.Vector3;
}

export class Section {
  readonly caps = new THREE.Group();
  handles: SectionHandle[] = [];
  private planes: THREE.Plane[] = [];
  private box = new THREE.Box3();
  private dir = new THREE.Vector3(1, 0, 0);
  private range: [number, number] = [0, 1];

  /** Cutting planes for a model and the settings; empty when no section is on. */
  update(model: THREE.Object3D | null, s: SectionSettings): THREE.Plane[] {
    this.dispose();
    this.planes = [];
    this.handles = [];
    if (!model) return this.planes;
    const box = this.box.setFromObject(model);
    if (box.isEmpty()) return this.planes;
    const center = box.getCenter(new THREE.Vector3());
    if (s.horizontal.on) {
      // keep what is below the height (like a floor plan cut); flip keeps the upper part
      const z = box.min.z + (box.max.z - box.min.z) * s.horizontal.height;
      this.planes.push(s.horizontal.flip ? new THREE.Plane(new THREE.Vector3(0, 0, 1), -z) : new THREE.Plane(new THREE.Vector3(0, 0, -1), z));
      this.handles.push({ kind: 'horizontal', point: new THREE.Vector3(center.x, center.y, z), normal: new THREE.Vector3(0, 0, 1) });
    }
    if (s.vertical.on) {
      const a = THREE.MathUtils.degToRad(s.vertical.angle);
      const n = this.dir.set(Math.cos(a), Math.sin(a), 0);
      // extent of the model along n, position 0…1 within it
      const corners = [box.min.x, box.max.x].flatMap(x => [box.min.y, box.max.y].map(y => n.x * x + n.y * y));
      this.range = [Math.min(...corners), Math.max(...corners)];
      const d = this.range[0] + (this.range[1] - this.range[0]) * s.vertical.pos;
      this.planes.push(s.vertical.flip ? new THREE.Plane(n.clone(), -d) : new THREE.Plane(n.clone().negate(), d));
      const p = center.clone().addScaledVector(n, d - n.dot(center));
      this.handles.push({ kind: 'vertical', point: p, normal: n.clone() });
    }
    const groups = new Map<string, { surface: THREE.Material; meshes: THREE.Mesh[] }>();
    model.traverse(o => {
      const m = o as THREE.Mesh;
      if (!m.isMesh || !m.visible) return; // hidden wall: no cap
      const surface = cutSurface(m);
      const g = groups.get(surface.uuid);
      if (g) g.meshes.push(m);
      else groups.set(surface.uuid, { surface, meshes: [m] });
    });
    const size = box.getSize(new THREE.Vector3()).length() * 2 + 1;
    let order = 1;
    this.planes.forEach(plane => {
      const others = this.planes.filter(p => p !== plane);
      for (const { surface, meshes } of groups.values()) {
        const stencil = new THREE.Group();
        for (const m of meshes) {
          for (const [side, op] of [[THREE.BackSide, THREE.IncrementWrapStencilOp], [THREE.FrontSide, THREE.DecrementWrapStencilOp]] as const) {
            const mat = new THREE.MeshBasicMaterial({
              side, clippingPlanes: [plane], depthWrite: false, depthTest: false, colorWrite: false,
              stencilWrite: true, stencilFunc: THREE.AlwaysStencilFunc, stencilFail: op, stencilZFail: op, stencilZPass: op,
            });
            const sm = new THREE.Mesh(m.geometry, mat);
            sm.matrixAutoUpdate = false;
            sm.matrix.copy(m.matrixWorld);
            sm.renderOrder = order;
            stencil.add(sm);
          }
        }
        const cap = new THREE.Mesh(capGeometry(size), capMaterial(surface, others));
        cap.onAfterRender = renderer => renderer.clearStencil(); // next group starts with an empty stencil
        cap.renderOrder = order + 0.5;
        // plane through its coplanar point, facing along the normal
        const p = plane.coplanarPoint(new THREE.Vector3());
        cap.position.copy(p);
        cap.lookAt(p.clone().sub(plane.normal));
        this.caps.add(stencil, cap);
        order++;
      }
    });
    // the model itself is clipped by all planes (also its shadow)
    model.traverse(o => {
      const mats = ((o as THREE.Mesh).material ?? []) as THREE.Material | THREE.Material[];
      for (const mat of Array.isArray(mats) ? mats : [mats]) {
        mat.clippingPlanes = this.planes.length ? this.planes : null;
        mat.clipShadows = true;
        mat.needsUpdate = true;
      }
    });
    return this.planes;
  }

  /** Setting value 0…1 of a plane moved to the point (clamped to the model). */
  valueAt(kind: SectionHandle['kind'], p: THREE.Vector3): number {
    const v = kind === 'horizontal'
      ? (p.z - this.box.min.z) / ((this.box.max.z - this.box.min.z) || 1)
      : (this.dir.dot(p) - this.range[0]) / ((this.range[1] - this.range[0]) || 1);
    return THREE.MathUtils.clamp(v, 0, 1);
  }

  private dispose(): void {
    this.caps.traverse(o => {
      const m = o as THREE.Mesh;
      if (m.isMesh) {
        (m.material as THREE.Material).dispose(); // textures belong to the model's materials
        if (m.geometry.type === 'PlaneGeometry') m.geometry.dispose(); // model geometries are shared
      }
    });
    this.caps.clear();
  }
}

/** Surface of the cut faces: building material of the body, else its own (first) material. */
function cutSurface(m: THREE.Mesh): THREE.Material {
  return (m.userData.cutMaterial as THREE.Material | undefined) ?? (Array.isArray(m.material) ? m.material[0] : m.material);
}

/** Cap plane with UVs in metres, so textures tile like on the bodies (repeat = 1 / tile size). */
function capGeometry(size: number): THREE.PlaneGeometry {
  const g = new THREE.PlaneGeometry(size, size);
  const pos = g.getAttribute('position');
  const uv = g.getAttribute('uv');
  for (let i = 0; i < pos.count; i++) uv.setXY(i, pos.getX(i), pos.getY(i));
  return g;
}

/** The surface material, drawn only where the stencil marks the inside of the cut solid. */
function capMaterial(surface: THREE.Material, clip: THREE.Plane[]): THREE.Material {
  const mat = surface.clone();
  Object.assign(mat, {
    clippingPlanes: clip, side: THREE.DoubleSide, polygonOffset: false,
    // opaque: transparent materials are drawn in a later pass, after the stencil was cleared
    transparent: false, opacity: 1, depthWrite: true,
    stencilWrite: true, stencilRef: 0, stencilFunc: THREE.NotEqualStencilFunc,
    stencilFail: THREE.ReplaceStencilOp, stencilZFail: THREE.ReplaceStencilOp, stencilZPass: THREE.ReplaceStencilOp,
  });
  return mat;
}
