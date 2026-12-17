// Exports: 3D view and floor plan as PNG or PDF. The plan PDF is vector at a true scale
// (default 1:50) on the smallest ISO A sheet it fits; PDF libraries load only on demand.

import type { PlanView } from './planView';
import type { Viewer } from './viewer';
import { locale, t } from './i18n';

/** ISO 216 A sizes in mm (portrait). */
const SHEETS: [string, number, number][] = [['A4', 210, 297], ['A3', 297, 420], ['A2', 420, 594], ['A1', 594, 841]];
const SCALES = [50, 100, 200, 500];
const TITLE_MM = 14;

function download(url: string, file: string): void {
  const a = Object.assign(document.createElement('a'), { href: url, download: file });
  document.body.appendChild(a);
  a.click();
  a.remove();
}

function stamp(): string {
  return new Date().toLocaleDateString(locale);
}

function safeName(name: string): string {
  return name.replace(/[^\p{L}\p{N}_.-]+/gu, '_') || 'objekt';
}

/** 3D file formats three.js writes itself (three/addons/exporters); DRACO needs an extra encoder and is left out. */
export type ModelFormat = 'glb' | 'gltf' | 'obj' | 'stl' | 'ply' | 'usdz';

/**
 * The visible bodies as a 3D file, in metres. glTF, USDZ and OBJ are written y-up (glTF and USDZ
 * require it, most OBJ readers expect it), STL and PLY z-up as in GDL. Materials and textures go
 * with glTF and USDZ; OBJ, STL and PLY carry geometry only.
 */
export async function export3dModel(viewer: Viewer, name: string, format: ModelFormat): Promise<void> {
  const root = viewer.exportRoot(format === 'glb' || format === 'gltf' || format === 'usdz' || format === 'obj');
  if (!root) throw new Error(t('Kein 3D-Modell vorhanden'));
  let data: BlobPart;
  let type = 'application/octet-stream';
  if (format === 'glb' || format === 'gltf') {
    const { GLTFExporter } = await import('three/addons/exporters/GLTFExporter.js');
    const out = await new GLTFExporter().parseAsync(root, { binary: format === 'glb' });
    data = out instanceof ArrayBuffer ? out : JSON.stringify(out);
    type = format === 'glb' ? 'model/gltf-binary' : 'model/gltf+json';
  } else if (format === 'obj') {
    const { OBJExporter } = await import('three/addons/exporters/OBJExporter.js');
    data = new OBJExporter().parse(root);
    type = 'text/plain';
  } else if (format === 'stl') {
    const { STLExporter } = await import('three/addons/exporters/STLExporter.js');
    data = new STLExporter().parse(root, { binary: true }) as DataView<ArrayBuffer>;
    type = 'model/stl';
  } else if (format === 'ply') {
    const { PLYExporter } = await import('three/addons/exporters/PLYExporter.js');
    data = await new Promise<ArrayBuffer>((resolve, reject) => {
      try {
        new PLYExporter().parse(root, r => resolve(r as ArrayBuffer), { binary: true });
      } catch (e) {
        reject(e);
      }
    });
  } else {
    const { USDZExporter } = await import('three/addons/exporters/USDZExporter.js');
    data = (await new USDZExporter().parseAsync(root)) as Uint8Array<ArrayBuffer>;
    type = 'model/vnd.usdz+zip';
  }
  const url = URL.createObjectURL(new Blob([data], { type }));
  download(url, `${safeName(name)}_3D.${format}`);
  setTimeout(() => URL.revokeObjectURL(url), 10000);
}

export function export3dPng(viewer: Viewer, name: string): void {
  download(viewer.snapshot(2), `${safeName(name)}_3D.png`);
}

export async function export3dPdf(viewer: Viewer, name: string): Promise<void> {
  const { jsPDF } = await import('jspdf');
  const url = viewer.snapshot(2, { white: true, jpeg: true });
  const img = await loadImage(url);
  const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4', compress: true });
  const [pw, ph] = [297, 210];
  const maxW = pw - 20, maxH = ph - 20 - TITLE_MM;
  const k = Math.min(maxW / img.width, maxH / img.height);
  const w = img.width * k, h = img.height * k;
  doc.addImage(url, 'JPEG', (pw - w) / 2, 10 + (maxH - h) / 2, w, h);
  titleBlock(doc, pw, ph, name, t('3D-Ansicht'));
  doc.save(`${safeName(name)}_3D.pdf`);
}

/** Plan as PNG: like the screen view (pixel line widths), 2400 px on the long side. */
export async function exportPlanPng(plan: PlanView, name: string, longSidePx = 2400): Promise<void> {
  download(await planPngUrl(plan, longSidePx), `${safeName(name)}_Grundriss.png`);
}

/** Plan as PNG data URL on white, $longSidePx on the long side (export, preview pictures). */
export async function planPngUrl(plan: PlanView, longSidePx: number): Promise<string> {
  const out = plan.exportSvg(50, 10, { longSidePx });
  if (!out) throw new Error(t('Kein Grundriss vorhanden'));
  const blobUrl = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(out.svg)], { type: 'image/svg+xml' }));
  try {
    const img = await loadImage(blobUrl);
    const c = document.createElement('canvas');
    c.width = Number(out.svg.getAttribute('width'));
    c.height = Number(out.svg.getAttribute('height'));
    const g = c.getContext('2d')!;
    g.fillStyle = '#fff';
    g.fillRect(0, 0, c.width, c.height);
    g.drawImage(img, 0, 0, c.width, c.height);
    return c.toDataURL('image/png');
  } finally {
    URL.revokeObjectURL(blobUrl);
  }
}

export async function exportPlanPdf(plan: PlanView, name: string): Promise<void> {
  const [{ jsPDF }] = await Promise.all([import('jspdf'), import('svg2pdf.js')]);
  // first of the usual scales (1:50 preferred) that fits on A4 … A1
  let chosen: { scale: number; sheet: [string, number, number]; landscape: boolean; w: number; h: number } | null = null;
  for (const scale of SCALES) {
    const out = plan.exportSvg(scale);
    if (!out) throw new Error(t('Kein Grundriss vorhanden'));
    for (const sheet of SHEETS) {
      for (const landscape of [true, false]) {
        const pw = landscape ? sheet[2] : sheet[1], ph = landscape ? sheet[1] : sheet[2];
        if (out.widthMm <= pw - 10 && out.heightMm <= ph - 10 - TITLE_MM) {
          chosen = { scale, sheet, landscape, w: pw, h: ph };
          break;
        }
      }
      if (chosen) break;
    }
    if (chosen) break;
  }
  if (!chosen) throw new Error(t('Grundriss passt auch 1:500 nicht auf A1'));
  const out = plan.exportSvg(chosen.scale)!;
  const doc = new jsPDF({ orientation: chosen.landscape ? 'landscape' : 'portrait', unit: 'mm', format: chosen.sheet[0].toLowerCase(), compress: true });
  // svg2pdf reads styles of attached elements: render the SVG off-screen
  const host = Object.assign(document.createElement('div'), { style: 'position:fixed;left:-99999px;top:0' });
  host.appendChild(out.svg);
  document.body.appendChild(host);
  try {
    const x = (chosen.w - out.widthMm) / 2;
    const y = 5 + (chosen.h - 10 - TITLE_MM - out.heightMm) / 2;
    await doc.svg(out.svg, { x, y, width: out.widthMm, height: out.heightMm });
  } finally {
    host.remove();
  }
  titleBlock(doc, chosen.w, chosen.h, name, t('Grundriss  ·  Maßstab 1:{scale}  ·  {sheet}', { scale: chosen.scale, sheet: chosen.sheet[0] }));
  doc.save(`${safeName(name)}_Grundriss_1-${chosen.scale}.pdf`);
}

function titleBlock(doc: import('jspdf').jsPDF, pw: number, ph: number, name: string, what: string): void {
  doc.setDrawColor(160);
  doc.setLineWidth(0.2);
  doc.line(10, ph - TITLE_MM, pw - 10, ph - TITLE_MM);
  doc.setTextColor(30);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(10);
  doc.text(name, 10, ph - TITLE_MM + 6);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  doc.text(what, 10, ph - TITLE_MM + 10.5);
  doc.text(`GDL Web Viewer  ·  ${stamp()}`, pw - 10, ph - TITLE_MM + 10.5, { align: 'right' });
}

function loadImage(url: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = () => reject(new Error(t('Bild konnte nicht erzeugt werden')));
    img.src = url;
  });
}
