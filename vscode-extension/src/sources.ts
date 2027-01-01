// src/sources.ts
// Pure logic without the VS Code API (tested with vitest): which object folder a file belongs to,
// whether an object is placeable, and which source file a viewer message refers to.
import * as fs from "fs";
import * as path from "path";

/** Script names of the viewer (server ObjectStore::SCRIPT_FILES) → files in 02_source/<object>/. */
export const SCRIPT_FILES: Record<string, string> = {
  master: "1-Master-Script.gdl",
  parameter: "2-Parameter-Script.gdl",
  "2d": "3-2D-Script.gdl",
  "3d": "4-3D-Script.gdl",
  ui: "5-Interface-Script.gdl",
  properties: "6-Properties-Script.gdl",
  forward: "7-Forward-Script.gdl",
  backward: "8-Backward-Script.gdl",
};

/** The same scripts in an HSF folder (LP_XMLConverter libpart2hsf): <object>/scripts/<short>.gdl */
export const HSF_SCRIPTS: Record<string, string> = {
  master: "1d.gdl",
  parameter: "vl.gdl",
  "2d": "2d.gdl",
  "3d": "3d.gdl",
  ui: "ui.gdl",
  properties: "pr.gdl",
  forward: "fwm.gdl",
  backward: "bwm.gdl",
};

/**
 * Names of the scripts folder of an HSF object (server FolderImporter::HSF_SCRIPT_DIRS): libpart2hsf writes
 * "scripts"; copies renamed by hand are read as well.
 */
export const HSF_SCRIPT_DIRS = ["scripts", "Scripts", "scripte", "Scripte", "skripte", "Skripte"];

export type Exists = (p: string) => boolean;
export type ReadHead = (p: string) => string | null;

const defaultExists: Exists = p => fs.existsSync(p);
const defaultReadHead: ReadHead = p => {
  try {
    const fd = fs.openSync(p, "r");
    try {
      const buf = Buffer.alloc(65536);
      const n = fs.readSync(fd, buf, 0, buf.length, 0);
      return buf.subarray(0, n).toString("utf8");
    } finally {
      fs.closeSync(fd);
    }
  } catch {
    return null;
  }
};

/** Source folders from the setting gdlViewer.sourceRoot: one path or a list; "~" = home folder. */
export function sourceRoots(value: unknown, home: string): string[] {
  const list: unknown[] = Array.isArray(value) ? value : [value];
  return list
    .filter((r): r is string => typeof r === "string" && r.trim() !== "")
    .map(r => r.trim().replace(/^~(?=[\\/]|$)/, home));
}

/** A file or folder below one of the source folders (the server shows nothing outside them). */
export function underRoots(file: string, roots: string[]): boolean {
  return roots.some(r => {
    const rel = path.relative(r, file);
    return rel !== "" && !rel.startsWith("..") && !path.isAbsolute(rel);
  });
}

/**
 * Folder to share for an object: the one holding its <name>.project (02_source/… → project → its parent). Without
 * 02_source: the innermost folder open in VS Code that holds the object (all objects below it form the library),
 * else the folder the object lies in.
 */
export function rootFor(dir: string, workspaceFolders: string[] = []): string {
  const project = projectOf(dir);
  if (project) return path.dirname(project);
  const inside = workspaceFolders.filter(w => underRoots(dir, [w])).sort((a, b) => b.length - a.length)[0];
  return inside ?? path.dirname(dir);
}

/** Setting value with one more folder ("~" for the home folder), entries as written so far; no duplicates. */
export function addRoot(current: unknown, folder: string, home: string): string[] {
  const list = (Array.isArray(current) ? current : [current]).filter((r): r is string => typeof r === "string" && r.trim() !== "");
  if (sourceRoots(list, home).some(r => path.resolve(r) === path.resolve(folder))) return list;
  const rel = path.relative(home, folder);
  const short = rel !== "" && !rel.startsWith("..") && !path.isAbsolute(rel) ? `~/${rel.split(path.sep).join("/")}` : folder;
  return [...list, short];
}

/** Scripts folder of an HSF object (one of HSF_SCRIPT_DIRS), null if there is none. */
export function hsfScriptsDir(dir: string, exists: Exists = defaultExists): string | null {
  for (const name of HSF_SCRIPT_DIRS) {
    if (exists(path.join(dir, name))) return path.join(dir, name);
  }
  return null;
}

/** HSF folder (libpartdata.xml, scripts/1d.gdl …) instead of a source folder (1-Master-Script.gdl …). */
export function isHsf(dir: string, exists: Exists = defaultExists): boolean {
  return exists(path.join(dir, "libpartdata.xml")) && hsfScriptsDir(dir, exists) !== null;
}

const isObjectDir = (dir: string, exists: Exists) => exists(path.join(dir, SCRIPT_FILES.master)) || isHsf(dir, exists);

/**
 * Object folder of a source file: the nearest folder below 02_source that holds a master script or is an
 * HSF folder (02_source/<object>/ or 02_source/<group>/<object>/, as the server's DevSource). Without 02_source
 * in the path: the file's own folder or the one above it (HSF: <object>/scripts/3d.gdl). Else null.
 */
export function objectDirOf(file: string, exists: Exists = defaultExists): string | null {
  const marker = `${path.sep}02_source${path.sep}`;
  const pos = file.indexOf(marker);
  if (pos < 0) {
    const dir = path.dirname(file);
    return [dir, path.dirname(dir)].find(d => d !== path.dirname(d) && isObjectDir(d, exists)) ?? null;
  }
  const sourceRoot = file.slice(0, pos + marker.length - 1);
  let dir = path.dirname(file);
  while (dir.length > sourceRoot.length) {
    if (isObjectDir(dir, exists)) return dir;
    dir = path.dirname(dir);
  }
  return null;
}

/**
 * Project of an object folder: the folder above its 02_source (<name>.project); without 02_source the innermost
 * shared folder that holds it (as the server's DevSource), else null.
 */
export function projectOf(dir: string, roots: string[] = []): string | null {
  const pos = dir.indexOf(`${path.sep}02_source${path.sep}`);
  if (pos >= 0) return dir.slice(0, pos);
  return roots.filter(r => underRoots(dir, [r])).sort((a, b) => b.length - a.length)[0] ?? null;
}

/**
 * Placeable object or macro — libpartdata.xml of an HSF folder or the library XML (IsPlaceable), else not
 * inside a "Makro(s)" folder (as DevSource).
 */
export function isPlaceable(dir: string, readHead: ReadHead = defaultReadHead, roots: string[] = []): boolean {
  const project = projectOf(dir, roots) ?? "";
  const gsm = path.basename(dir);
  const head = readHead(path.join(dir, "libpartdata.xml")) ?? readHead(path.join(project, "05_library_xml", gsm, `${gsm}.xml`));
  const m = head?.match(/IsPlaceable(?:="|>\s*)(true|false)/);
  if (m) return m[1] === "true";
  return !/[\\/]makros?[\\/]/i.test(dir.slice(project.length));
}

/**
 * Source file of a viewer message. Script names: "3d", "master" … for the shown object,
 * "Makro <name>: 3d" for a called macro (found by folder name among the project's objects).
 * "context" (the viewer's own environment script) and unknown names give null.
 */
export function fileOf(script: string, objectDir: string, dirs: Record<string, string>, exists: Exists = defaultExists): string | null {
  const macro = /^Makro (.+?): (\w+)$/.exec(script);
  const type = (macro ? macro[2] : script).toLowerCase();
  if (!SCRIPT_FILES[type]) return null;
  const inDir = (dir: string) => {
    const scripts = isHsf(dir, exists) ? hsfScriptsDir(dir, exists) : null;
    return scripts ? path.join(scripts, HSF_SCRIPTS[type]) : path.join(dir, SCRIPT_FILES[type]);
  };
  if (!macro) return inDir(objectDir);
  const name = path.basename(macro[1].replace(/\\/g, "/")).replace(/\.gsm$/i, "").toLowerCase();
  const dir = Object.values(dirs).find(d => path.basename(d).toLowerCase() === name);
  return dir ? inDir(dir) : null;
}

export interface ViewerMessage { script: string; line?: number | null; message: string; }
export interface ViewerUnknown { view: string; cmd: string; n: number; at?: { script: string; line: number } }
export interface ViewerResult {
  type: "gdl-viewer:result";
  object: string;
  dir: string;
  dirs: Record<string, string>;
  errors: ViewerMessage[];
  warnings: ViewerMessage[];
  prints: { script: string; line?: number | null; text: string }[];
  unknown: ViewerUnknown[];
}

export type Severity = "error" | "warning" | "information";
export interface DiagRecord { file: string; line0: number; severity: Severity; message: string; }

/**
 * Viewer result → diagnostics per source line. Errors stay errors; commands the viewer cannot
 * draw yet are warnings; interpreter warnings (often due to the missing Archicad environment,
 * e.g. uninitialised GLOB_ variables) are information. Messages without a file go to `unplaced`.
 */
export function buildDiagnostics(r: ViewerResult): { diagnostics: DiagRecord[]; unplaced: string[] } {
  const diagnostics: DiagRecord[] = [];
  const unplaced: string[] = [];
  const add = (script: string, line: number | null | undefined, severity: Severity, message: string) => {
    const file = fileOf(script, r.dir, r.dirs);
    if (!file) {
      unplaced.push(`${script}${line ? ` ${line}` : ""}: ${message}`);
      return;
    }
    diagnostics.push({ file, line0: Math.max(0, (line ?? 1) - 1), severity, message });
  };
  for (const e of r.errors) add(e.script, e.line, "error", e.message);
  for (const u of r.unknown) {
    const text = `Befehl unbekannt, bitte nachpflegen: ${u.cmd} (${u.view}, ${u.n}×)`;
    if (u.at && u.at.line) add(u.at.script, u.at.line, "warning", text);
    else unplaced.push(text);
  }
  for (const w of r.warnings) add(w.script, w.line, "information", w.message);
  return { diagnostics, unplaced };
}
