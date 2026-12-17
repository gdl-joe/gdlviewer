import type { AttributeCatalogue, ModelResponse } from './types';
import { lang, t } from './i18n';

const ENDPOINT = '/api.php';

/** query parameters sent with every request (local live preview: src=<object folder>) */
let extra = lang === 'en' ? '&lang=en' : '';
export function setExtraParams(params: Record<string, string>): void {
  // English interface: the server translates the interpreter's messages (I18n\\Messages)
  extra = Object.entries({ ...params, ...(lang === 'en' ? { lang: 'en' } : {}) }).map(([k, v]) => `&${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('');
}

/** Local live preview: which object to show and when its sources were saved last. */
export interface DevInfo {
  id: string;
  dir: string;
  project: string;
  stamp: number;
  dirs: Record<string, string>;
}

export async function fetchDev(src: string, current?: string): Promise<DevInfo | null> {
  const q = new URLSearchParams({ action: 'dev', src });
  if (current) q.set('current', current);
  const res = await fetch(`${ENDPOINT}?${q}`);
  return res.ok ? res.json() : null;
}

export interface ModelRequest {
  values?: Record<string, unknown>;
  changed?: string;
  value?: unknown;
  button?: number;
  views?: ('3d' | '2d' | 'ui')[];
  /** wall build-up around doors/windows (id of a favourite) */
  wall?: string;
  /** position of a door/window in the wall (SYMB_MIRRORED, SYMB_ROTANGLE 180, WIDO_REVEAL_SIDE) */
  place?: Placement;
}

export interface Placement {
  mirrored: boolean;
  rotated: boolean;
  flipped: boolean;
  /** sill height in m: the opening above the floor */
  elevation: number;
  /** reveal depth in m (WIDO_SILL); null: the object's AC_wido_sill */
  sill: number | null;
}

export interface ObjectInfo {
  id: string;
  /** GSM name as in Archicad */
  name: string;
  /** name in the language of the viewer (Archicad packages, .libpack), when it differs */
  label?: string;
  library: string | null;
  libraryTitle: string | null;
  /** folder inside the library ("Makros/Main 27"), empty in the root */
  folder?: string;
  /** a preview picture (embedded index 0) exists */
  preview?: boolean;
}

/**
 * Why sources could not be read (broken config.json, path not found) — the server only tells this to
 * requests from its own computer; filled by listObjects().
 */
export let sourceProblems: string[] = [];

/**
 * Placeable objects; optional filters: library id, collections (ordner, comma-separated — also hidden ones),
 * GSM names; id = an object that is listed in any case (embedding of a single object of a hidden collection).
 */
export async function listObjects(filter: { lib?: string; ordner?: string; gsm?: string; id?: string } = {}): Promise<ObjectInfo[]> {
  const q = new URLSearchParams({ action: 'objects' });
  if (filter.lib) q.set('lib', filter.lib);
  if (filter.ordner) q.set('ordner', filter.ordner);
  if (filter.gsm) q.set('gsm', filter.gsm);
  if (filter.id) q.set('id', filter.id);
  const res = await fetch(`${ENDPOINT}?${q}${extra}`);
  const json = await res.json();
  sourceProblems = Array.isArray(json.problems) ? json.problems.filter((p: unknown) => typeof p === 'string') : [];
  return json.objects ?? [];
}

/** Reading of the collections (desktop app): running, n of total, title; available = such a reading exists here. */
export interface SyncStatus { available: boolean; running: boolean; n?: number; total?: number; title?: string; changed?: number; at?: number }

export async function fetchSyncStatus(): Promise<SyncStatus | null> {
  try {
    const res = await fetch(`${ENDPOINT}?action=sync-status`);
    return res.ok ? res.json() : null;
  } catch {
    return null;
  }
}

export async function fetchAttributes(): Promise<AttributeCatalogue | null> {
  try {
    const res = await fetch(`${ENDPOINT}?action=attributes`);
    return res.ok ? res.json() : null;
  } catch {
    return null;
  }
}

export function imageUrl(id: string, name: string): string {
  return `${ENDPOINT}?action=image&id=${encodeURIComponent(id)}&name=${encodeURIComponent(name)}${extra}`;
}

export async function fetchModel(id: string, req: ModelRequest = {}): Promise<ModelResponse> {
  const res = await fetch(`${ENDPOINT}?action=model&id=${encodeURIComponent(id)}${extra}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(req),
  });
  if (!res.ok) {
    throw new Error(t('Server antwortet mit {status}', { status: res.status }));
  }
  return res.json();
}

/** Standalone use: send a chosen folder (sources + pictures) to the server, kept there for an hour. */
export async function uploadFolder(files: { path: string; data: string }[]): Promise<{ token: string; objects: (ObjectInfo & { placeable: boolean })[] }> {
  const res = await fetch(`${ENDPOINT}?action=upload${lang === 'en' ? '&lang=en' : ''}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ files }),
  });
  const json = await res.json();
  if (!res.ok || !json.ok) throw new Error(json.error ?? t('Server antwortet mit {status}', { status: res.status }));
  return json;
}
