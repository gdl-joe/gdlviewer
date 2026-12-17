// three.js viewport: Z up (GDL convention), orbit controls, fit to model, sun with shadows.

import * as THREE from 'three';
import { TransformControls } from 'three/addons/controls/TransformControls.js';
import { SECTION_DEFAULT, Section, type SectionHandle, type SectionSettings } from './section';

/** Light setting of the 3D view (angles in degrees, azimuth 0 = from +x, counter-clockwise). */
export interface Lighting {
  shadows: boolean;
  /** surroundings mirrored in glossy surfaces (glass, water, metal, lacquer — sceneBuilder: Archicad specular/shine) */
  reflections: boolean;
  azimuth: number;
  elevation: number;
  sun: number;
  ambient: number;
}

export const LIGHT_PRESETS: Record<'archicad' | 'sun', Lighting> = {
  // Archicad surfaces are ambient-heavy (e.g. ambient 93 %, diffuse 41 %): mostly soft light
  archicad: { shadows: false, reflections: true, azimuth: 236, elevation: 50, sun: 1.0, ambient: 3.0 },
  sun: { shadows: true, reflections: true, azimuth: 225, elevation: 40, sun: 2.8, ambient: 1.3 },
};
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { drag3, groups3, handles3, type Group3 } from './hotspot3d';
import type { HeightField } from './projection';
import { CHECK_CURSOR, HOTSPOT_PINK } from './hotspotStyle';
import type { Hotspot } from './types';
import { locale } from './i18n';

export class Viewer {
  private wallVisible = true;
  readonly renderer: THREE.WebGLRenderer;
  readonly scene = new THREE.Scene();
  readonly camera: THREE.PerspectiveCamera;
  readonly controls: OrbitControls;
  private model: THREE.Object3D | null = null;
  private grid: THREE.GridHelper;
  private firstFit = true;
  private readonly viewDir = new THREE.Vector3(0.55, -0.7, 0.45).normalize();
  private readonly hemi = new THREE.HemisphereLight(0xffffff, 0x9a9a9a, 3.0);
  private readonly sun = new THREE.DirectionalLight(0xffffff, 1.0);
  private readonly ground = new THREE.Mesh(new THREE.PlaneGeometry(1, 1), new THREE.ShadowMaterial({ opacity: 0.28 }));
  private lighting: Lighting = { ...LIGHT_PRESETS.archicad };
  /** a soft room as surroundings for reflections; each material decides how much it mirrors (envMapIntensity) */
  private readonly environment: THREE.Texture;

  constructor(private readonly host: HTMLElement) {
    this.renderer = new THREE.WebGLRenderer({ antialias: true, stencil: true }); // stencil: filled section caps
    this.renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
    this.renderer.shadowMap.enabled = true;
    this.renderer.localClippingEnabled = true; // live sections (section.ts)
    this.renderer.shadowMap.type = THREE.PCFSoftShadowMap;
    host.appendChild(this.renderer.domElement);

    const pmrem = new THREE.PMREMGenerator(this.renderer);
    this.environment = pmrem.fromScene(reflectionSurroundings(), 0.02).texture;
    pmrem.dispose();
    this.scene.environment = this.environment;

    this.scene.background = new THREE.Color(0xeff1f3);
    this.camera = new THREE.PerspectiveCamera(35, 1, 0.01, 1000);
    this.camera.up.set(0, 0, 1);
    this.camera.position.set(6, -8, 5);

    this.controls = new OrbitControls(this.camera, this.renderer.domElement);
    this.controls.enableDamping = true;

    this.scene.add(this.hemi);
    this.sun.shadow.mapSize.set(2048, 2048);
    this.sun.shadow.bias = -0.0004;
    this.sun.shadow.normalBias = 0.02;
    this.scene.add(this.sun, this.sun.target);
    const fill = new THREE.DirectionalLight(0xffffff, 0.25);
    fill.position.set(6, 4, 3);
    this.scene.add(fill);
    // invisible floor that only shows the cast shadow
    this.ground.receiveShadow = true;
    this.ground.visible = false;
    this.scene.add(this.ground);

    this.grid = makeGrid(false);
    this.scene.add(this.grid);

    // graphical editing: grabbing a moving hotspot comes before orbiting (capture phase)
    this.renderer.domElement.addEventListener('pointerdown', e => this.grabHotspot(e), { capture: true });
    // check mark cursor over a moving hotspot (as in Archicad)
    this.renderer.domElement.addEventListener('pointermove', e => {
      if (e.buttons === 0) this.renderer.domElement.style.cursor = this.handleAt(e) >= 0 ? CHECK_CURSOR : '';
    });
    // a click (no drag) on a body reports its source line
    this.renderer.domElement.addEventListener('pointerdown', e => {
      this.pickStart = e.button === 0 ? { x: e.clientX, y: e.clientY, t: performance.now() } : null;
    });
    this.renderer.domElement.addEventListener('pointerup', e => this.pick(e));

    new ResizeObserver(() => this.resize()).observe(host);
    this.resize();
    this.renderer.setAnimationLoop(() => {
      this.controls.update();
      this.renderer.render(this.scene, this.camera);
    });
  }

  /**
   * Visible bodies of the model for a file export: no edges, hotspots or helpers, the wall only when
   * shown; world transforms baked into the meshes (geometry and materials are shared, not copied).
   * yUp turns GDL's z-up into the y-up of glTF, USDZ and OBJ. Live sections are not applied.
   */
  exportRoot(yUp: boolean): THREE.Group | null {
    if (!this.model) return null;
    this.model.updateMatrixWorld(true);
    const root = new THREE.Group();
    root.name = 'GDL Web Viewer';
    this.model.traverse(o => {
      const mesh = o as THREE.Mesh;
      if (!mesh.isMesh || !this.shown(mesh)) return;
      const copy = new THREE.Mesh(mesh.geometry, mesh.material);
      copy.name = mesh.name;
      mesh.matrixWorld.decompose(copy.position, copy.quaternion, copy.scale);
      root.add(copy);
    });
    if (!root.children.length) return null;
    if (yUp) root.rotation.x = -Math.PI / 2;
    root.updateMatrixWorld(true);
    return root;
  }

  /** Bounding box of the object's bodies (metres, z up; the viewer's wall left out) — gdl-probe reports it. */
  bounds(): { min: number[]; max: number[] } | null {
    if (!this.model) return null;
    this.model.updateMatrixWorld(true);
    const box = new THREE.Box3();
    this.model.traverse(o => {
      if ((o as THREE.Mesh).isMesh && !isWall(o)) box.expandByObject(o);
    });
    return box.isEmpty() ? null : { min: box.min.toArray(), max: box.max.toArray() };
  }

  setModel(obj: THREE.Object3D): void {
    if (this.model) {
      this.scene.remove(this.model);
      dispose(this.model);
    }
    this.model = obj;
    this.applyWallVisibility();
    obj.traverse(o => {
      if ((o as THREE.Mesh).isMesh) {
        o.castShadow = true;
        o.receiveShadow = true;
      }
    });
    this.scene.add(obj);
    this.updateSection();
    this.placeSun();
    this.buildDimensions();
    if (this.firstFit) {
      this.fit();
      this.firstFit = false;
    }
  }

  private readonly section = new Section();
  private sectionSettings: SectionSettings = structuredClone(SECTION_DEFAULT);

  /** Called while a cutting plane is dragged in the 3D view (to sync the sliders). */
  onSectionDrag: ((s: SectionSettings) => void) | null = null;
  private sectionGizmos: { kind: SectionHandle['kind']; ctrl: TransformControls; target: THREE.Object3D }[] = [];

  /** Horizontal / vertical cutting planes with filled cut surfaces. */
  setSection(s: SectionSettings): void {
    this.sectionSettings = structuredClone(s);
    if (!this.section.caps.parent) this.scene.add(this.section.caps);
    this.updateSection();
  }

  private updateSection(): void {
    this.section.update(this.model, this.sectionSettings);
    this.placeSectionGizmos();
  }

  /**
   * One arrow per active cutting plane: drag it along the plane normal to move the cut.
   * The arrow sits on the plane at the model centre.
   */
  private placeSectionGizmos(): void {
    const wanted = this.section.handles;
    for (const g of this.sectionGizmos.filter(g => !wanted.some(h => h.kind === g.kind))) {
      g.ctrl.detach();
      this.scene.remove(g.ctrl.getHelper(), g.target);
      g.ctrl.dispose();
    }
    this.sectionGizmos = this.sectionGizmos.filter(g => wanted.some(h => h.kind === g.kind));
    for (const h of wanted) {
      let g = this.sectionGizmos.find(x => x.kind === h.kind);
      if (!g) {
        const target = new THREE.Object3D();
        const ctrl = new TransformControls(this.camera, this.renderer.domElement);
        ctrl.setMode('translate');
        ctrl.setSpace('local');
        ctrl.showY = ctrl.showZ = false; // only the local x axis = plane normal
        ctrl.setSize(0.8);
        ctrl.attach(target);
        ctrl.addEventListener('dragging-changed', e => { this.controls.enabled = !e.value; });
        const kind = h.kind;
        ctrl.addEventListener('objectChange', () => this.dragSection(kind, target.position));
        this.scene.add(target, ctrl.getHelper());
        g = { kind, ctrl, target };
        this.sectionGizmos.push(g);
      }
      if (!g.ctrl.dragging) {
        g.target.position.copy(h.point);
        g.target.quaternion.setFromUnitVectors(new THREE.Vector3(1, 0, 0), h.normal);
      }
    }
  }

  private dragSection(kind: SectionHandle['kind'], p: THREE.Vector3): void {
    const v = this.section.valueAt(kind, p);
    if (kind === 'horizontal') this.sectionSettings.horizontal.height = v;
    else this.sectionSettings.vertical.pos = v;
    this.section.update(this.model, this.sectionSettings);
    this.onSectionDrag?.(structuredClone(this.sectionSettings));
  }

  setLighting(l: Lighting): void {
    this.lighting = { ...l };
    this.hemi.intensity = l.ambient;
    this.sun.intensity = l.sun;
    this.sun.castShadow = l.shadows;
    this.ground.visible = l.shadows;
    this.scene.environment = l.reflections !== false ? this.environment : null;
    this.placeSun();
  }

  /** Sun direction from azimuth/elevation; shadow camera and floor sized to the model. */
  private placeSun(): void {
    const box = this.model ? new THREE.Box3().setFromObject(this.model) : new THREE.Box3();
    const center = box.isEmpty() ? new THREE.Vector3() : box.getCenter(new THREE.Vector3());
    const radius = box.isEmpty() ? 5 : Math.max(box.getBoundingSphere(new THREE.Sphere()).radius, 0.1);
    const az = THREE.MathUtils.degToRad(this.lighting.azimuth);
    const el = THREE.MathUtils.degToRad(this.lighting.elevation);
    const dir = new THREE.Vector3(Math.cos(el) * Math.cos(az), Math.cos(el) * Math.sin(az), Math.sin(el));
    this.sun.position.copy(center).addScaledVector(dir, radius * 4);
    this.sun.target.position.copy(center);
    const cam = this.sun.shadow.camera;
    // the shadow on the floor reaches further than the model at a low sun
    const reach = radius * (1 + Math.min(4, 1 / Math.tan(Math.max(el, 0.15))));
    cam.left = -reach; cam.right = reach; cam.top = reach; cam.bottom = -reach;
    cam.near = radius * 0.5;
    cam.far = radius * 8 + reach;
    cam.updateProjectionMatrix();
    const floor = box.isEmpty() ? 0 : box.min.z;
    this.ground.scale.set(reach * 2.2, reach * 2.2, 1);
    this.ground.position.set(center.x, center.y, floor - 0.0005);
  }

  /**
   * Current 3D view as image data URL ($scale × screen resolution). For print: white
   * background without grid ($white) and JPEG instead of PNG.
   */
  snapshot(scale = 2, opts: { white?: boolean; jpeg?: boolean } = {}): string {
    const r = this.renderer;
    const old = r.getPixelRatio();
    const bg = this.scene.background;
    const grid = this.grid.visible;
    if (opts.white) {
      this.scene.background = new THREE.Color(0xffffff);
      this.grid.visible = false;
    }
    const gizmos = this.sectionGizmos.map(g => g.ctrl.getHelper());
    for (const h of gizmos) h.visible = false; // no drag arrows in exports
    r.setPixelRatio(old * scale);
    r.setSize(this.host.clientWidth || 1, this.host.clientHeight || 1, false);
    r.render(this.scene, this.camera);
    const url = opts.jpeg ? r.domElement.toDataURL('image/jpeg', 0.92) : r.domElement.toDataURL('image/png');
    this.scene.background = bg;
    this.grid.visible = grid;
    for (const h of gizmos) h.visible = true;
    r.setPixelRatio(old);
    this.resize();
    return url;
  }

  /** Light background like the Archicad 3D window, or the dark app theme. */
  setLightBackground(light: boolean): void {
    this.whiteBackground = light;
    this.applyBackground();
  }

  /** App theme: 3D background and grid follow the light/dark interface. */
  setTheme(theme: 'light' | 'dark'): void {
    this.theme = theme;
    this.applyBackground();
    this.setHotspots(this.hotspotState.list, this.hotspotState.visible); // colour follows the theme
    this.buildDimensions();
  }

  // ---- dimensions (display stack "Bemaßung"): doors/windows A × B of the opening, other objects the
  // bounding box of their bodies (without the wall); drawn over the model, not exported, not picked

  private dimSpec: DimSpec | null = null;
  private dimLayer: THREE.Group | null = null;

  setDimensions(spec: DimSpec | null): void {
    this.dimSpec = spec;
    this.buildDimensions();
  }

  private buildDimensions(): void {
    if (this.dimLayer) {
      this.scene.remove(this.dimLayer);
      this.dimLayer.traverse(o => {
        const m = o as THREE.Mesh;
        m.geometry?.dispose();
        const mat = m.material as THREE.SpriteMaterial | undefined;
        mat?.map?.dispose();
        mat?.dispose();
      });
      this.dimLayer = null;
    }
    const spec = this.dimSpec;
    if (!spec || !this.model) return;
    const box = new THREE.Box3();
    this.model.traverse(o => {
      if ((o as THREE.Mesh).isMesh && !isWall(o)) box.expandByObject(o);
    });
    if (box.isEmpty()) return;
    const size = box.getSize(new THREE.Vector3());
    const off = Math.min(0.3, Math.max(0.05, Math.max(size.x, size.y, size.z) * 0.06));
    const color = this.theme === 'light' ? 0x2463eb : 0x6593ff; // --accent
    const lines: number[] = [];
    const group = new THREE.Group();
    // a dimension: line from a to b, ticks across it (direction t), label beyond its middle (direction n)
    const dim = (a: THREE.Vector3, b: THREE.Vector3, t: THREE.Vector3, n: THREE.Vector3, label: string) => {
      const tick = t.clone().multiplyScalar(off * 0.35);
      lines.push(...a.toArray(), ...b.toArray());
      for (const p of [a, b]) lines.push(...p.clone().sub(tick).toArray(), ...p.clone().add(tick).toArray());
      // without size attenuation a sprite of height h covers h · P[1][1] / 2 of the view height
      const pxPerUnit = (this.renderer.domElement.clientHeight || 600) * this.camera.projectionMatrix.elements[5] / 2;
      group.add(dimLabel(label, a.clone().add(b).multiplyScalar(0.5).add(n.clone().multiplyScalar(off * 0.9)), color, pxPerUnit));
    };
    const v = (x: number, y: number, z: number) => new THREE.Vector3(x, y, z);
    if (spec.kind === 'opening') {
      // opening system stood up (rotX 90): x along the wall, z up, the outside towards +y
      const y = box.max.y;
      const x0 = -spec.a / 2;
      const x1 = spec.a / 2;
      const z0 = spec.z0 - off;
      dim(v(x0, y, z0), v(x1, y, z0), v(0, 0, 1), v(0, 0, -1), `A = ${de3(spec.a)}`);
      const x = x0 - off;
      dim(v(x, y, spec.z0), v(x, y, spec.z0 + spec.b), v(1, 0, 0), v(-1, 0, 0), `B = ${de3(spec.b)}`);
    } else {
      // the parameter's name where its value is the measured size (1 mm), else only the size
      const named = (axis: 'x' | 'y' | 'z', value: number) => {
        const p = spec.names[axis];
        return p && Math.abs(p.value - value) < 0.001 ? `${p.name} = ${de3(value)}` : de3(value);
      };
      dim(v(box.min.x, box.min.y - off, box.min.z), v(box.max.x, box.min.y - off, box.min.z), v(0, 1, 0), v(0, -1, 0), named('x', size.x));
      dim(v(box.max.x + off, box.min.y, box.min.z), v(box.max.x + off, box.max.y, box.min.z), v(1, 0, 0), v(1, 0, 0), named('y', size.y));
      dim(v(box.min.x - off, box.min.y - off, box.min.z), v(box.min.x - off, box.min.y - off, box.max.z), v(1, 0, 0), v(-1, -1, 0).normalize(), named('z', size.z));
    }
    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(lines, 3));
    const segs = new THREE.LineSegments(g, new THREE.LineBasicMaterial({ color, depthTest: false, transparent: true }));
    segs.renderOrder = 9;
    group.add(segs);
    this.dimLayer = group;
    this.scene.add(group);
  }

  private theme: 'light' | 'dark' = 'dark';
  private whiteBackground = false;

  private applyBackground(): void {
    const light = this.theme === 'light';
    // design tokens --view (light #eff1f3, dark #12161b)
    this.scene.background = new THREE.Color(this.whiteBackground ? 0xffffff : light ? 0xeff1f3 : 0x12161b);
    // GridHelper colours are fixed at construction: replace the grid for the theme
    const old = this.grid;
    this.grid = makeGrid(light);
    this.grid.position.copy(old.position);
    this.grid.visible = !this.whiteBackground;
    this.scene.remove(old);
    old.geometry.dispose();
    (old.material as THREE.Material).dispose();
    this.scene.add(this.grid);
  }


  /**
   * Top view of the current model as an image (stand-in for PROJECT2 3, 270, …):
   * white surfaces hide what lies below, edges are drawn in black.
   */
  topView(pxPerMetre = 400): { url: string; x0: number; y0: number; x1: number; y1: number } | null {
    if (!this.model) return null;
    const box = new THREE.Box3().setFromObject(this.model);
    if (box.isEmpty()) return null;
    const w = box.max.x - box.min.x, h = box.max.y - box.min.y;
    const pw = Math.min(2048, Math.max(64, Math.round(w * pxPerMetre)));
    const ph = Math.min(2048, Math.max(64, Math.round(h * pxPerMetre)));
    const cam = new THREE.OrthographicCamera(box.min.x, box.max.x, box.max.y, box.min.y, 0.01, (box.max.z - box.min.z) + 2);
    cam.position.set(0, 0, box.max.z + 1);
    cam.up.set(0, 1, 0);
    cam.lookAt(0, 0, box.min.z - 1);
    // the camera looks down -z; position x/y = 0 because the frustum is given in world x/y
    cam.updateProjectionMatrix();

    const white = new THREE.MeshBasicMaterial({ color: 0xffffff, side: THREE.DoubleSide, polygonOffset: true, polygonOffsetFactor: 1, polygonOffsetUnits: 1 });
    const black = new THREE.LineBasicMaterial({ color: 0x000000 });
    const saved: [THREE.Mesh | THREE.LineSegments, THREE.Material | THREE.Material[]][] = [];
    this.model.traverse(o => {
      if ((o as THREE.Mesh).isMesh) {
        saved.push([o as THREE.Mesh, (o as THREE.Mesh).material]);
        (o as THREE.Mesh).material = white;
      } else if ((o as THREE.LineSegments).isLineSegments) {
        saved.push([o as THREE.LineSegments, (o as THREE.LineSegments).material]);
        (o as THREE.LineSegments).material = black;
      }
    });
    const edges = this.model.getObjectByName('edges');
    const edgesVisible = edges?.visible ?? true;
    if (edges) edges.visible = true;

    const r = this.offscreen ??= new THREE.WebGLRenderer({ antialias: true, preserveDrawingBuffer: true, alpha: true });
    r.setPixelRatio(1);
    r.setSize(pw, ph, false);
    r.setClearColor(0xffffff, 0);
    const scene = new THREE.Scene();
    scene.add(this.model);
    r.shadowMap.enabled = false;
    r.render(scene, cam);
    const url = r.domElement.toDataURL('image/png');
    this.scene.add(this.model);

    for (const [o, m] of saved) o.material = m as never;
    if (edges) edges.visible = edgesVisible;
    white.dispose();
    black.dispose();
    return { url, x0: box.min.x, y0: box.min.y, x1: box.max.x, y1: box.max.y };
  }

  private offscreen: THREE.WebGLRenderer | null = null;

  private hotspotLayer: THREE.Group | null = null;
  private hotspotState: { list: Hotspot[]; visible: boolean } = { list: [], visible: false };

  /** Graphical editing in 3D: called with the parameter(s) and new value(s) when a moving hotspot is dropped. */
  onHotspotEdit: ((changes: { ref: { name: string; idx: number[] }; value: number }[]) => void) | null = null;

  /** Click on a body: its source (script, line) — set only for open sources (ModelService). */
  onPick: ((src: [string, number]) => void) | null = null;
  private pickStart: { x: number; y: number; t: number } | null = null;

  /** First body under the pointer that is not cut away by the live section; reports its source. */
  private pick(e: PointerEvent): void {
    const start = this.pickStart;
    this.pickStart = null;
    if (!start || !this.onPick || !this.model) return;
    if (Math.hypot(e.clientX - start.x, e.clientY - start.y) > 5 || performance.now() - start.t > 500) return;
    const rect = this.renderer.domElement.getBoundingClientRect();
    const ndc = new THREE.Vector2(((e.clientX - rect.left) / rect.width) * 2 - 1, -((e.clientY - rect.top) / rect.height) * 2 + 1);
    const ray = new THREE.Raycaster();
    ray.setFromCamera(ndc, this.camera);
    const meshes: THREE.Object3D[] = [];
    this.model.traverse(o => {
      if ((o as THREE.Mesh).isMesh && this.shown(o)) meshes.push(o);
    });
    for (const hit of ray.intersectObjects(meshes, false)) {
      const mesh = hit.object as THREE.Mesh;
      const mat = Array.isArray(mesh.material) ? mesh.material[hit.face?.materialIndex ?? 0] : mesh.material;
      if ((mat?.clippingPlanes ?? []).some(p => p.distanceToPoint(hit.point) < 0)) continue;
      const src = mesh.userData.src as [string, number] | undefined;
      if (src) this.onPick(src);
      return; // the nearest body counts, also when it has no source (wall)
    }
  }

  /** Object and all its parents visible (the wall switch hides a parent group). */
  private shown(o: THREE.Object3D): boolean {
    for (let p: THREE.Object3D | null = o; p && p !== this.scene; p = p.parent) if (!p.visible) return false;
    return true;
  }

  /** Position of a parameter in the parameter list (coincident hotspots: higher one wins). */
  paramOrder: (name: string) => number = () => 0;

  private handleSets: Group3[][] = [];
  private handlePoints: THREE.Points | null = null;

  setHotspots(list: Hotspot[], visible: boolean): void {
    this.hotspotState = { list, visible };
    if (this.hotspotLayer) {
      this.scene.remove(this.hotspotLayer);
      this.hotspotLayer.traverse(o => {
        const pts = o as THREE.Points;
        pts.geometry?.dispose();
        (pts.material as THREE.Material | undefined)?.dispose();
      });
      this.hotspotLayer = null;
    }
    this.handleSets = [];
    this.handlePoints = null;
    if (!visible) return;
    const group = new THREE.Group();
    const sets = handles3(groups3(list), this.paramOrder);
    const moving = new Set(sets.flat().map(g => g.moving));
    const points = (pts: number[], color: THREE.ColorRepresentation, size: number, shape: 'dot' | 'diamond') => {
      const g = new THREE.BufferGeometry();
      g.setAttribute('position', new THREE.Float32BufferAttribute(pts, 3));
      const p = new THREE.Points(g, new THREE.PointsMaterial({ color, size, sizeAttenuation: false, depthTest: false, transparent: true, map: spriteTexture(shape), alphaTest: 0.5 }));
      p.renderOrder = 10;
      group.add(p);
      return p;
    };
    // static hotspots: round, black (white on the dark theme); moving hotspots: pink diamonds
    const pts = list.filter(h => !h.hidden && !moving.has(h)).flatMap(h => [h.p[0], h.p[1], h.p[2] ?? 0]);
    if (pts.length) points(pts, this.theme === 'light' ? 0x14161c : 0xf4f4f5, 8, 'dot');
    if (sets.length) {
      this.handleSets = sets;
      this.handlePoints = points(sets.flatMap(s => [s[0].moving.p[0], s[0].moving.p[1], s[0].moving.p[2] ?? 0]), HOTSPOT_PINK, 14, 'diamond');
    }
    this.hotspotLayer = group;
    this.scene.add(group);
  }

  /** Index of the moving hotspot under the pointer (within 9 px), or -1. */
  private handleAt(e: PointerEvent): number {
    if (!this.handleSets.length || !this.handlePoints) return -1;
    const rect = this.renderer.domElement.getBoundingClientRect();
    const screen = (p: number[]) => {
      const v = new THREE.Vector3(p[0], p[1], p[2] ?? 0).project(this.camera);
      return [(v.x + 1) / 2 * rect.width, (1 - v.y) / 2 * rect.height, v.z] as const;
    };
    let best = -1, bestD = 9;
    this.handleSets.forEach((set, i) => {
      const [x, y, z] = screen(set[0].moving.p);
      const d = Math.hypot(x - (e.clientX - rect.left), y - (e.clientY - rect.top));
      if (z < 1 && d <= bestD) { best = i; bestD = d; }
    });
    return best;
  }

  /** Pointer on a moving hotspot: drag it along its constraint, set the value on release. */
  private grabHotspot(e: PointerEvent): void {
    if (e.button !== 0 || !this.handlePoints) return;
    const best = this.handleAt(e);
    if (best < 0) return;
    const rect = this.renderer.domElement.getBoundingClientRect();
    e.stopImmediatePropagation(); // no orbiting
    e.preventDefault();
    const set = this.handleSets[best];
    const g = set[0];
    const pos = this.handlePoints.geometry.getAttribute('position') as THREE.BufferAttribute;
    // guide line from the base (length) / centre (angle) — for a free pair from the start point
    const from = set.length > 1 ? g.moving.p : g.kind === 'length' ? g.base.p : g.anchor.p;
    const guideGeo = new THREE.BufferGeometry().setFromPoints([new THREE.Vector3(from[0], from[1], from[2] ?? 0), new THREE.Vector3(from[0], from[1], from[2] ?? 0)]);
    const guide = new THREE.Line(guideGeo, new THREE.LineDashedMaterial({ color: HOTSPOT_PINK, dashSize: 0.03, gapSize: 0.02, depthTest: false, transparent: true }));
    guide.renderOrder = 11;
    this.scene.add(guide);
    const label = Object.assign(document.createElement('div'), { className: 'hs-label' });
    this.host.appendChild(label);
    const names = set.map(s => `${s.param}${s.idx.length ? `[${s.idx.join('][')}]` : ''}`);
    const fmt = (s: Group3, v: number) => `${v.toFixed(s.kind === 'angle' ? 2 : 3).replace('.', ',')}${s.kind === 'angle' ? '°' : ''}`;
    let values: number[] = [];
    const caster = new THREE.Raycaster();
    const move = (ev: PointerEvent) => {
      caster.setFromCamera(new THREE.Vector2(((ev.clientX - rect.left) / rect.width) * 2 - 1, -((ev.clientY - rect.top) / rect.height) * 2 + 1), this.camera);
      const r = drag3(set, caster.ray);
      if (!r) return;
      values = r.values;
      pos.setXYZ(best, r.p.x, r.p.y, r.p.z);
      pos.needsUpdate = true;
      guideGeo.attributes.position.setXYZ(1, r.p.x, r.p.y, r.p.z);
      guideGeo.attributes.position.needsUpdate = true;
      guide.computeLineDistances();
      label.style.left = `${ev.clientX - rect.left + 12}px`;
      label.style.top = `${ev.clientY - rect.top - 24}px`;
      label.textContent = set.map((s, i) => `${names[i]} = ${fmt(s, values[i])}`).join('   ');
    };
    const up = () => {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      this.scene.remove(guide);
      guideGeo.dispose();
      (guide.material as THREE.Material).dispose();
      label.remove();
      if (values.length && values.every(Number.isFinite) && this.onHotspotEdit) {
        this.onHotspotEdit(set.map((s, i) => ({ ref: { name: s.param, idx: s.idx }, value: values[i] })));
      }
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
  }

  /**
   * Height of a model's surface seen from above (PROJECT2 hidden lines, projection.ts): the model
   * rendered once into a float target that stores world z — the highest surface wins the depth test.
   * About 1 px per mm, at most 2048 px per side.
   */
  heightField(root: THREE.Object3D): HeightField | null {
    const box = new THREE.Box3().setFromObject(root);
    if (box.isEmpty()) return null;
    const pad = 0.01;
    const x0 = box.min.x - pad, y0 = box.min.y - pad, x1 = box.max.x + pad, y1 = box.max.y + pad;
    const ppm = Math.min(1000, 2048 / Math.max(x1 - x0, y1 - y0));
    const w = Math.max(2, Math.ceil((x1 - x0) * ppm)), h = Math.max(2, Math.ceil((y1 - y0) * ppm));
    const target = new THREE.WebGLRenderTarget(w, h, { type: THREE.FloatType, format: THREE.RGBAFormat, depthBuffer: true });
    const cam = new THREE.OrthographicCamera(x0, x0 + w / ppm, y0 + h / ppm, y0, 0.001, box.max.z - box.min.z + 2);
    cam.position.set(0, 0, box.max.z + 1);
    cam.up.set(0, 1, 0);
    cam.lookAt(0, 0, box.min.z - 1);
    cam.updateProjectionMatrix();
    const material = new THREE.ShaderMaterial({
      side: THREE.DoubleSide,
      vertexShader: 'varying float vZ; void main() { vec4 w = modelMatrix * vec4(position, 1.0); vZ = w.z; gl_Position = projectionMatrix * viewMatrix * w; }',
      fragmentShader: 'varying float vZ; void main() { gl_FragColor = vec4(vZ, 1.0, 0.0, 1.0); }',
    });
    const scene = new THREE.Scene();
    const parent = root.parent;
    scene.add(root);
    scene.overrideMaterial = material;
    const r = this.renderer;
    const oldTarget = r.getRenderTarget();
    const oldColor = r.getClearColor(new THREE.Color());
    const oldAlpha = r.getClearAlpha();
    const oldClipping = r.localClippingEnabled;
    r.localClippingEnabled = false;
    r.setRenderTarget(target);
    r.setClearColor(0x000000, 0);
    r.clear();
    r.render(scene, cam);
    const data = new Float32Array(w * h * 4);
    r.readRenderTargetPixels(target, 0, 0, w, h, data);
    r.setRenderTarget(oldTarget);
    r.setClearColor(oldColor, oldAlpha);
    r.localClippingEnabled = oldClipping;
    scene.remove(root);
    if (parent) parent.add(root);
    target.dispose();
    material.dispose();
    return {
      ppm, w, h, x0, y0,
      at(x: number, y: number) {
        const i = Math.floor((x - x0) * ppm), j = Math.floor((y - y0) * ppm);
        if (i < 0 || j < 0 || i >= w || j >= h) return null;
        const k = (j * w + i) * 4;
        return data[k + 1] > 0.5 ? data[k] : null;
      },
      covered(i: number, j: number) {
        return data[(j * w + i) * 4 + 1] > 0.5;
      },
    };
  }

  /**
   * Surfaces seen from above (PROJECT2 view polygons with 3D attributes): the model rendered unlit,
   * each material in a colour that encodes its number; cut faces (userData.sectionFace) stay empty —
   * they are the cut polygons. Same pixel grid as heightField. colors: number → surface colour (#rrggbb).
   */
  surfaceMap(root: THREE.Object3D): { w: number; h: number; x0: number; y0: number; ppm: number; id(i: number, j: number): number; colors: Map<number, string> } | null {
    const box = new THREE.Box3().setFromObject(root);
    if (box.isEmpty()) return null;
    const pad = 0.01;
    const x0 = box.min.x - pad, y0 = box.min.y - pad, x1 = box.max.x + pad, y1 = box.max.y + pad;
    const ppm = Math.min(1000, 2048 / Math.max(x1 - x0, y1 - y0));
    const w = Math.max(2, Math.ceil((x1 - x0) * ppm)), h = Math.max(2, Math.ceil((y1 - y0) * ppm));
    const target = new THREE.WebGLRenderTarget(w, h, { type: THREE.UnsignedByteType, format: THREE.RGBAFormat, depthBuffer: true });
    const cam = new THREE.OrthographicCamera(x0, x0 + w / ppm, y0 + h / ppm, y0, 0.001, box.max.z - box.min.z + 2);
    cam.position.set(0, 0, box.max.z + 1);
    cam.up.set(0, 1, 0);
    cam.lookAt(0, 0, box.min.z - 1);
    cam.updateProjectionMatrix();
    // one flat colour per material: number n → (n & 255, n >> 8 & 255, 1)
    const ids = new Map<THREE.Material, number>();
    const colors = new Map<number, string>();
    const flat = new Map<number, THREE.MeshBasicMaterial>();
    const restore: [THREE.Mesh, THREE.Material | THREE.Material[]][] = [];
    const flatFor = (m: THREE.Material): THREE.Material => {
      let n = 0;
      if (!m.userData?.sectionFace) {
        n = ids.get(m) ?? 0;
        if (!n) {
          n = ids.size + 1;
          ids.set(m, n);
          const c = (m as THREE.MeshStandardMaterial).color;
          colors.set(n, m.userData?.surfaceColor ?? (c ? `#${c.getHexString()}` : '#bfbfbf'));
        }
      }
      let f = flat.get(n);
      if (!f) {
        f = new THREE.MeshBasicMaterial({ side: THREE.DoubleSide });
        f.color.setRGB((n & 255) / 255, ((n >> 8) & 255) / 255, n ? 1 : 0, THREE.LinearSRGBColorSpace);
        flat.set(n, f);
      }
      return f;
    };
    root.traverse(o => {
      const mesh = o as THREE.Mesh;
      if (!mesh.isMesh) return;
      restore.push([mesh, mesh.material]);
      mesh.material = Array.isArray(mesh.material) ? mesh.material.map(flatFor) : flatFor(mesh.material);
    });
    const scene = new THREE.Scene();
    const parent = root.parent;
    scene.add(root);
    const r = this.renderer;
    const oldTarget = r.getRenderTarget();
    const oldColor = r.getClearColor(new THREE.Color());
    const oldAlpha = r.getClearAlpha();
    const oldClipping = r.localClippingEnabled;
    r.localClippingEnabled = false;
    r.setRenderTarget(target);
    r.setClearColor(0x000000, 0);
    r.clear();
    r.render(scene, cam);
    const data = new Uint8Array(w * h * 4);
    r.readRenderTargetPixels(target, 0, 0, w, h, data);
    r.setRenderTarget(oldTarget);
    r.setClearColor(oldColor, oldAlpha);
    r.localClippingEnabled = oldClipping;
    scene.remove(root);
    if (parent) parent.add(root);
    for (const [mesh, mat] of restore) mesh.material = mat;
    for (const f of flat.values()) f.dispose();
    target.dispose();
    return {
      w, h, x0, y0, ppm, colors,
      id(i: number, j: number) {
        const k = (j * w + i) * 4;
        return data[k + 2] > 127 ? data[k] + (data[k + 1] << 8) : 0;
      },
    };
  }

  /** Wall around a door/window (bodies with userData.wall) on/off; sections follow. */
  setWallVisible(visible: boolean): void {
    this.wallVisible = visible;
    this.applyWallVisibility();
    this.updateSection();
  }

  private applyWallVisibility(): void {
    this.model?.traverse(o => {
      if (o.userData.wall) o.visible = this.wallVisible;
    });
  }

  setEdges(visible: boolean): void {
    const edges = this.model?.getObjectByName('edges');
    if (edges) edges.visible = visible;
  }

  /** Preset views (debugging and later toolbar). */
  view(name: string): void {
    const dirs: Record<string, [number, number, number]> = {
      top: [0, -0.0001, 1], front: [0, -1, 0.0001], side: [1, 0, 0.0001], iso: [0.55, -0.7, 0.45],
    };
    this.viewDir.set(...(dirs[name] ?? dirs.iso)).normalize();
    this.fit();
  }

  /** Move the camera towards the target (f < 1) or away from it (buttons + / −). */
  zoomBy(f: number): void {
    const offset = this.camera.position.clone().sub(this.controls.target).multiplyScalar(f);
    this.camera.position.copy(this.controls.target).add(offset);
    this.controls.update();
  }

  fit(): void {
    if (!this.model) return;
    this.resize(); // the host may have just changed size (left column follows the dialog width)
    const box = new THREE.Box3().setFromObject(this.model);
    if (box.isEmpty()) return;
    const center = box.getCenter(new THREE.Vector3());
    const radius = box.getBoundingSphere(new THREE.Sphere()).radius || 1;
    // the narrower of the vertical and horizontal field of view (portrait viewport: horizontal)
    const half = THREE.MathUtils.degToRad(this.camera.fov / 2);
    const halfMin = Math.min(half, Math.atan(Math.tan(half) * this.camera.aspect));
    const dist = radius / Math.sin(halfMin) * 1.1;
    const dir = this.viewDir;
    this.camera.position.copy(center).addScaledVector(dir, dist);
    this.camera.near = dist / 100;
    this.camera.far = dist * 100;
    this.camera.updateProjectionMatrix();
    this.controls.target.copy(center);
    this.grid.position.set(center.x, center.y, 0);
    this.placeSun();
  }

  private resize(): void {
    const w = this.host.clientWidth || 1;
    const h = this.host.clientHeight || 1;
    this.renderer.setSize(w, h, false);
    this.camera.aspect = w / h;
    this.camera.updateProjectionMatrix();
    if (this.dimLayer) this.buildDimensions(); // labels keep their size on screen
  }
}

function makeGrid(light: boolean): THREE.GridHelper {
  // design tokens --grid (light #dcdfe4, dark #212831), centre lines one step stronger
  const grid = light ? new THREE.GridHelper(20, 40, 0xc8cdd4, 0xdcdfe4) : new THREE.GridHelper(20, 40, 0x2f3742, 0x212831);
  grid.rotateX(Math.PI / 2); // XZ grid → XY plane
  return grid;
}

function dispose(obj: THREE.Object3D): void {
  obj.traverse(o => {
    const any = o as THREE.Mesh;
    any.geometry?.dispose();
  });
}

/** Dimensions: doors/windows the opening A × B from height z0; else the bounding box, axes named after parameters. */
export type DimSpec = { kind: 'opening'; a: number; b: number; z0: number }
  | { kind: 'box'; names: Partial<Record<'x' | 'y' | 'z', { name: string; value: number }>> };

/** Body of the viewer's wall piece (bodies with userData.wall, also inside groups). */
function isWall(o: THREE.Object3D): boolean {
  for (let p: THREE.Object3D | null = o; p; p = p.parent) if (p.userData.wall) return true;
  return false;
}

/** German number with three decimals ("2,500"). */
function de3(v: number): string {
  return v.toLocaleString(locale, { minimumFractionDigits: 3, maximumFractionDigits: 3, useGrouping: false });
}

/** Label of a dimension: IBM Plex Mono in the accent colour, constant size on screen. */
function dimLabel(text: string, at: THREE.Vector3, color: number, pxPerUnit: number): THREE.Sprite {
  const px = 36; // drawn at twice the 18 px of the design
  const c = document.createElement('canvas');
  const ctx = c.getContext('2d')!;
  ctx.font = `500 ${px}px "IBM Plex Mono", ui-monospace, monospace`;
  const w = Math.ceil(ctx.measureText(text).width) + 16;
  c.width = w;
  c.height = px + 16;
  ctx.font = `500 ${px}px "IBM Plex Mono", ui-monospace, monospace`;
  ctx.textBaseline = 'middle';
  ctx.textAlign = 'center';
  ctx.fillStyle = `#${color.toString(16).padStart(6, '0')}`;
  ctx.fillText(text, w / 2, c.height / 2);
  const tex = new THREE.CanvasTexture(c);
  tex.colorSpace = THREE.SRGBColorSpace;
  const sprite = new THREE.Sprite(new THREE.SpriteMaterial({ map: tex, depthTest: false, transparent: true, sizeAttenuation: false }));
  // 18 px text = 26 px sprite (padding of the canvas)
  const h = 26 / Math.max(100, pxPerUnit);
  sprite.scale.set((h * c.width) / c.height, h, 1);
  sprite.position.copy(at);
  sprite.renderOrder = 11;
  return sprite;
}

/** White disc or diamond on transparent ground: shape of point sprites (coloured by the material, shared). */
const sprites: Partial<Record<'dot' | 'diamond', THREE.CanvasTexture>> = {};
function spriteTexture(shape: 'dot' | 'diamond'): THREE.CanvasTexture {
  const done = sprites[shape];
  if (done) return done;
  const c = Object.assign(document.createElement('canvas'), { width: 64, height: 64 });
  const ctx = c.getContext('2d')!;
  ctx.fillStyle = '#fff';
  ctx.beginPath();
  if (shape === 'dot') ctx.arc(32, 32, 31, 0, Math.PI * 2);
  else { ctx.moveTo(32, 0); ctx.lineTo(64, 32); ctx.lineTo(32, 64); ctx.lineTo(0, 32); ctx.closePath(); }
  ctx.fill();
  return (sprites[shape] = new THREE.CanvasTexture(c));
}

/**
 * Surroundings mirrored in glossy surfaces (Z up like the model): sky above, a bright horizon, dark ground and two
 * soft light panels — enough structure that glass, water, metal and lacquer show a horizon line and highlights.
 */
function reflectionSurroundings(): THREE.Scene {
  const scene = new THREE.Scene();
  const geo = new THREE.SphereGeometry(50, 48, 24);
  const pos = geo.getAttribute('position');
  const colors: number[] = [];
  const sky = new THREE.Color(0x8fb1db), horizon = new THREE.Color(0xf4f6f8), ground = new THREE.Color(0x5b5e63), deep = new THREE.Color(0x2f3135);
  const c = new THREE.Color();
  for (let i = 0; i < pos.count; i++) {
    // the sphere's own y axis points up in three.js: use it as height
    const h = pos.getY(i) / 50;
    if (h >= 0) c.copy(horizon).lerp(sky, Math.pow(h, 0.6));
    else c.copy(ground).lerp(deep, Math.min(1, -h * 2));
    colors.push(c.r, c.g, c.b);
  }
  geo.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
  const dome = new THREE.Mesh(geo, new THREE.MeshBasicMaterial({ vertexColors: true, side: THREE.BackSide }));
  dome.rotation.x = Math.PI / 2; // y up → z up
  scene.add(dome);
  const panel = (x: number, y: number, z: number, w: number, h: number) => {
    const m = new THREE.Mesh(new THREE.PlaneGeometry(w, h), new THREE.MeshBasicMaterial({ color: new THREE.Color(6, 6, 6), side: THREE.DoubleSide }));
    m.position.set(x, y, z);
    m.lookAt(0, 0, 0);
    scene.add(m);
  };
  panel(-25, -30, 22, 22, 12);
  panel(32, 10, 28, 14, 10);

  return scene;
}
