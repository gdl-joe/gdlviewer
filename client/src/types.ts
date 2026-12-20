// Shapes of the JSON returned by server/public/api.php (action=model / parameters).

export type Vec2 = [number, number];
export type Vec3 = [number, number, number];
/** 3×4 row-major affine matrix [r00 r01 r02 tx, r10 r11 r12 ty, r20 r21 r22 tz] */
export type Mat34 = number[];

interface BodyBase {
  m: Mat34;
  mat: string;
  pen: number | string;
  cuts?: number[];
  /** piece of the wall around a door/window (added by the viewer, switchable) */
  wall?: boolean;
  /** surface of the cut faces in live sections (building material) → Scene.materials */
  cut?: string;
  /** CPRISM_ & co.: materials of top, bottom and side faces (→ Scene.materials) */
  mats?: [string, string, string];
  /** source of the body: script ("3d", "master", "Makro <name>: 3d") and line — only for open sources */
  src?: [string, number];
}

export type Body =
  | (BodyBase & { t: 'box'; size: Vec3 })
  | (BodyBase & { t: 'cyl'; h: number; r1: number; r2: number; seg: number })
  | (BodyBase & { t: 'sphere'; r: number; seg: number })
  | (BodyBase & { t: 'ellips'; h: number; r: number; seg: number })
  | (BodyBase & { t: 'extrude'; contours: Vec2[][]; d: Vec3 })
  | (BodyBase & { t: 'revolve'; profile: Vec2[]; alpha: number; seg: number; /** disc at the first / last point, side face at the start / end angle */ caps?: boolean[] })
  | (BodyBase & { t: 'tube'; rings: Vec3[][]; cross: Vec2[]; caps: [boolean, boolean]; /** side edge visible per cross-section point (TUBE status) */ lateral?: boolean[] })
  /** triangles computed on the server (PLANE, POLY, PGON, SLAB, ELBOW …); closed = solid */
  /** triMat: material per triangle (index into mats) — SPRISM_{2}…, REVOLVE{2}… */
  | (BodyBase & { t: 'mesh'; pos: number[]; closed?: boolean; triMat?: number[] })
  /** 3D lines (LIN_): pairs of points, drawn in the pen colour */
  | (BodyBase & { t: 'lines'; pos: number[]; color: string })
  /** 3D TEXT: letters extruded by d; size = font size in metres (DEFINE STYLE mm / 1000) */
  | (BodyBase & { t: 'text3d'; text: string; d: number; size: number; font: string; anchor: number; face: number })
  /** PICTURE: image (library name or index) on an a × b rectangle in the x-y plane */
  | (BodyBase & { t: 'picture'; image: string; a: number; b: number })
  /** GROUP operations: a ∪/− /∩ b (each a list of bodies) */
  /** SWEEPGROUP: op 'sweep', a = the group, b empty, v = vector (world), method 1 = flat end */
  | (BodyBase & { t: 'csg'; op: 'add' | 'sub' | 'isect' | 'sweep'; a: Body[]; b: Body[]; v?: Vec3; method?: number });

export type Cut = (
  | { t: 'plane'; point: Vec3; normal: Vec3; mat: string }
  | { t: 'poly'; pts: Vec2[]; dir: Vec3; m: Mat34; mat: string }
  /**
   * CUTPOLYA / CUTFORM (contours: outline, then holes): prism along dir (s = distance), pyramid towards the apex dir or wedge
   * towards a ridge parallel to y through dir (s = 0 at apex/ridge, 1 in the x-y plane);
   * s0/s1 null = infinite
   */
  | { t: 'loft'; kind: 'prism' | 'pyramid' | 'wedge'; contours: Vec2[][]; dir: Vec3; s0: number | null; s1: number | null; m: Mat34; mat: string }
  /** CUTSHAPE: U (x > 0) or L (x < 0) shaped, infinite in y and +z */
  | { t: 'shape'; x: number; m: Mat34; mat: string }
) & {
  op?: 'isect';
  /** faces made by this cut count as cut polygons (PROJECT2{3} status 1/2); false: status bit 2 "normal surfaces" */
  section?: boolean;
};

/** Archicad surface (from the attribute table): colour 0…1, opacity 0…1. */
export interface Appearance {
  color: Vec3;
  opacity: number;
  name: string;
  /** Archicad specular and shine as 0…1, diffuse 0…1 (reflections) */
  specular?: number;
  shine?: number;
  diffuse?: number;
  /** Archicad texture: image, size of one tile in metres, rotation in degrees */
  texture: { url?: string; size: [number, number]; rotation: number; /** DEFINE TEXTURE: library picture (like PICTURE) */ image?: string } | null;
}

/** HOTSPOT / HOTSPOT2: position, type (0 plain, 1/2 length base/moving, 4/5 angle base/moving), edited parameter */
export interface Hotspot {
  p: number[];
  type: number;
  hidden: boolean;
  param?: string;
  /** array element of the parameter (e.g. x[4]) */
  idx?: number[];
  clockwise?: boolean;
  paper?: boolean;
  editableBase?: boolean;
}

/** file written by the object via the TEXT add-on (OPEN/OUTPUT) */
export interface OutputFile {
  name: string;
  size: number;
  content: string;
  truncated: boolean;
}

/** Script ("3d", "master", "Makro <name>: 2d" …) and line a message refers to. */
export interface ScriptLine {
  script: string;
  line: number;
}

export interface Scene {
  bodies: Body[];
  cuts: Cut[];
  hotspots: Hotspot[];
  unsupported: Record<string, number>;
  /** first script line of each unsupported command */
  unsupportedAt?: Record<string, ScriptLine>;
  materials: Record<string, Appearance>;
  ok: boolean;
  error: { script: string; message: string; line?: number } | null;
  ms: number;
}

export interface ParamOptions {
  values: (number | string)[];
  descriptions: string[] | null;
  ranges: { lo: number | null; loIncl: boolean; hi: number | null; hiIncl: boolean; stepStart: number | null; step: number | null }[];
  custom: boolean;
}

export interface Param {
  name: string;
  type: string;
  description: string;
  value: number | string | unknown[] | null;
  child: boolean;
  bold: boolean;
  hidden: boolean;
  locked: boolean;
  dims?: [number, number];
  options?: ParamOptions;
}

export interface ModelResponse {
  ok: boolean;
  error: { script: string; message: string; line?: number } | null;
  rounds: number;
  parameters: Param[];
  warnings: number;
  files?: OutputFile[];
  /** only where the sources are open (selfGDL, local live preview) */
  messages?: {
    warnings: { script: string; line: number; message: string }[];
    prints: { script: string; line: number; text: string }[];
  };
  /** door/window: wall build-ups to choose from (server resources/wall-presets.json) and the one used */
  walls?: { choices: { id: string; name: string; thickness: number }[]; current: string };
  /** subtype (doors/windows) and the scripts with content */
  object?: { subtype: string | null; scripts: string[] };
  /** door/window: its position in the wall as the server used it */
  /** sill: reveal depth chosen in the viewer (null: the object's), sillUsed: the one in effect */
  place?: { mirrored: boolean; rotated: boolean; flipped: boolean; elevation: number; sill: number | null; sillUsed?: number };
  scene: Scene | null;
  plan: Plan | null;
  ui: Dialog | null;
}

// ---- floor plan (2D script) ----

export type PlanItem = (
  | {
      t: 'path'; pts: [number, number][]; closed: boolean; role?: 'hole';
      /** several closed outlines filled together (even-odd: holes stay open) — PROJECT2 cut/view polygons */
      loops?: [number, number][][];
      stroke?: { color: string; width: number; lineType: number };
      /** transform: pattern placement [a, b, c, d, e, f] (POLY2_B{2}… local origin / direction / distortion) */
      fill?: PlanFill;
    }
  | { t: 'text'; x: number; y: number; text: string; size: number; font: string; anchor: number; face: number; angle: number; color: string }
  /** PICTURE2: image (library name or index) on the parallelogram p0, pa (end of a), pb (end of b) */
  | { t: 'image'; image: string; p0: [number, number]; pa: [number, number]; pb: [number, number] }
) & {
  /** script and line of the drawing command or the projected 3D body (open sources only) */
  src?: [string, number];
};

export type PlanStroke = { color: string; width: number; lineType: number };
/** gradient fill in plan coordinates: fill colour at the start (radial: up to fr), background or transparent at the end */
export type PlanGradient =
  | { t: 'linear'; x1: number; y1: number; x2: number; y2: number }
  | { t: 'radial'; cx: number; cy: number; r: number; fr: number };
export type PlanFill = { pattern: string | null; color: string; background: string | null; transform?: number[] | null; gradient?: PlanGradient };

/**
 * Part of a PROJECT2 between two cut heights (null = open): method 0 none, 1 wire frame, 2 hidden lines,
 * 3 shading, 4 hidden lines with polygon; modifiers 32 (2D attributes), 2048 / 4096 (only view / cut part);
 * parts 1 cut polygons, 2 cut edges, 4 view polygons, 8 view edges; 2D attributes of the cut and view part.
 */
export interface ProjectionSlice {
  method: number; mods: number; parts: number; lower: number | null; upper: number | null;
  cut: { fill: PlanFill; stroke: PlanStroke };
  view: { fill: PlanFill; stroke: PlanStroke };
}

export interface Plan {
  items: PlanItem[];
  /** line types defined in the script (DEFINE LINE_TYPE …), negative indices */
  lineTypes?: AttributeCatalogue['lineTypes'];
  /** PROJECT2 calls: projection code (method), angle, mask; m = 2D system at the call; status for PROJECT2{3} */
  projections: {
    method: number; angle: number; mask: number; pen: number;
    m?: Mat34; stroke?: PlanStroke; suffix?: number | null; status?: number | null;
    fill?: PlanFill | null;
    /** what to draw: one slice for PROJECT2–{3}, numCutplanes + 1 for PROJECT2{4} (from the bottom) */
    slices?: ProjectionSlice[];
    /** project the 3D hotspots as static 2D hotspots ({3} status 16/32, {4} statusParts) */
    hotspots?: boolean;
    /** surfaces with opacity below 0.5 hide nothing ({3} modifier 16384, {4} useTransparency) */
    transparent?: boolean;
    /** index into projectionScenes */
    scene?: number;
  }[];
  /** PROJECT2: the 3D models computed again for the floor plan (GLOB_CONTEXT 2), one per PARAMETERS set */
  projectionScenes?: (Pick<Scene, 'bodies' | 'cuts' | 'materials'> & { hotspots?: number[][] })[];
  hotspots: Hotspot[];
  /** door/window: the wall piece around it (skins from the context), cut in the browser (wallPlan.ts) */
  wall?: {
    x0: number; x1: number; top: number; bottom: number;
    skins: { top: number; bottom: number; fill: PlanFill; end?: PlanStroke }[];
    faces: Extract<PlanItem, { t: 'path' }>[];
    /** default opening: x range, across the whole wall; null when the 2D script has WALLHOLE2 (run 9) */
    hole: [number, number] | null;
  } | null;
  /** WALLHOLE2 / WALLBLOCK2 outlines (per command its loops) */
  wallParts?: { holes?: [number, number][][][]; blocks?: [number, number][][][] };
  unsupported: Record<string, number>;
  unsupportedAt?: Record<string, ScriptLine>;
  scale: number;
  ok: boolean;
  error: { script: string; message: string; line?: number } | null;
  ms: number;
}

// ---- settings dialog (Interface script) ----

export interface ParamRef {
  name: string;
  idx: number[];
}

type Style = { size: number; face: number };
type Base = { page: number; tooltip?: string };

export type DialogElement =
  | (Base & { type: 'out'; text: string; x: number; y: number; w: number; h: number; align: number; style: Style })
  | (Base & {
      type: 'in'; variant: number; param: ParamRef; x: number; y: number; w: number; h: number; style: Style;
      method?: number; picture?: string | number; items?: { picture: string | number; text: string; value: number | string | null }[];
      /** picture catalogue: images in the picture and rows, cell size, image size (pixels) */
      strip?: [number, number]; cell?: [number, number]; image?: [number, number];
    })
  | (Base & { type: 'textstyle'; param: ParamRef; mask: number; x: number; y: number; w: number; h: number; gap: number | null })
  | (Base & { type: 'radio'; param: ParamRef; value: number | string; text: string; picture?: string | number; x: number; y: number; w: number; h: number; style: Style })
  /** UI_LISTFIELD with its UI_LISTITEMs: rows of parameter fields */
  | (Base & {
      type: 'list'; x: number; y: number; w: number; h: number; icons: boolean; headers: [string, string];
      items: {
        id: number; param: ParamRef; child: boolean; picture: string | number; text: string;
        /** UI_CUSTOM_POPUP_LISTITEM: the value is chosen in a custom popup */
        popup?: { grouping: number; shown: string; options: { value: number | string; path: string[] }[] };
      }[];
    })
  /** UI_CUSTOM_POPUP_INFIELD: options with their group path (last entry = shown text) */
  | (Base & { type: 'popup'; param: ParamRef; x: number; y: number; w: number; h: number; grouping: number; shown: string; options: { value: number | string; path: string[] }[] })
  | (Base & { type: 'pict'; picture: string | number; x: number; y: number; w: number; h: number; mask: number })
  | (Base & { type: 'sep'; x1: number; y1: number; x2: number; y2: number })
  | (Base & { type: 'group'; text: string; x: number; y: number; w: number; h: number })
  | (Base & { type: 'button'; kind: string; text: string; picture?: string | number; x: number; y: number; w: number; h: number; id: number | null; url: string | null; style: Style })
  /** UI_COLORPICKER: three parameters red, green, blue (0 … 1) */
  | (Base & { type: 'color'; params: [ParamRef, ParamRef, ParamRef]; x: number; y: number; w: number; h: number })
  /** UI_SLIDER: an integer parameter between its range limits; vertical if higher than wide */
  | (Base & { type: 'slider'; param: ParamRef; x: number; y: number; w: number; h: number; segments: number; style: number })
  /** UI_PICT_PUSHCHECKBUTTON: a Boolean parameter as a toggle button with a picture (or text) */
  | (Base & { type: 'pushcheck'; param: ParamRef; text: string; picture: string | number; frame: boolean; x: number; y: number; w: number; h: number; style: Style });

export interface Dialog {
  title: string;
  width: number;
  height: number;
  currentPage: number;
  pages: Record<string, { parent: number; title: string; image: string | number }>;
  /** parameter given to UI_CURRENT_PAGE (holds the page; set when paging) */
  pageParam?: string;
  elements: DialogElement[];
  ok: boolean;
  error: { script: string; message: string; line?: number } | null;
  /** UI commands (and variants) the viewer does not know yet */
  unsupported?: Record<string, number>;
  unsupportedAt?: Record<string, ScriptLine>;
}

export interface AttributeCatalogue {
  materials: { idx: number; name: string; color: [number, number, number]; texture: string | null }[];
  buildingMaterials: { idx: number; name: string; id: string; surface: string; color: [number, number, number]; texture: string | null; fill: string | null }[];
  pens: { idx: number; color: [number, number, number]; width: number }[];
  fills: { idx: number; name: string; pattern: string | null; type: string }[];
  lineTypes: {
    idx: number; name: string; kind: string; period: number; height: number;
    items: { t: 'dash' | 'dot' | 'seg' | 'arc' | 'circle' | 'sep'; b?: number; l?: number; x?: number; y?: number; p?: number[] }[];
  }[];
  /** parts: contours of [x, y, arc angle to the next node] and the surface colour of each component */
  profiles: { idx: number; name: string; parts: { contours: [number, number, number][][]; color: [number, number, number] }[] }[];
}
