// Small previews of Archicad attributes for the pickers: fill patterns (8×8 bitmap),
// line types (dash/symbol items in paper mm) and surfaces (texture or colour).

import type { AttributeCatalogue } from './types';

type LineType = AttributeCatalogue['lineTypes'][number];

const fillCache = new Map<string, string>();

/** CSS background for Archicad's 8×8 fill bitmap (one hex byte per row, MSB = left pixel). */
export function fillBackground(pattern: string | null | undefined): string {
  if (!pattern || !/^[0-9A-F]{16}$/i.test(pattern)) return 'transparent';
  let url = fillCache.get(pattern);
  if (!url) {
    const scale = 2;
    const c = document.createElement('canvas');
    c.width = c.height = 8 * scale;
    const g = c.getContext('2d')!;
    g.fillStyle = '#fff';
    g.fillRect(0, 0, c.width, c.height);
    g.fillStyle = '#000';
    for (let row = 0; row < 8; row++) {
      const byte = parseInt(pattern.substr(row * 2, 2), 16);
      for (let col = 0; col < 8; col++) {
        if (byte & (0x80 >> col)) g.fillRect(col * scale, row * scale, scale, scale);
      }
    }
    url = c.toDataURL();
    fillCache.set(pattern, url);
  }
  return `#fff url(${url}) repeat`;
}

export function rgb(c: [number, number, number]): string {
  return `rgb(${Math.round(c[0] * 255)}, ${Math.round(c[1] * 255)}, ${Math.round(c[2] * 255)})`;
}

/** CSS background of a surface: texture thumbnail if available, otherwise its colour. */
export function surfaceBackground(color: [number, number, number], texture: string | null | undefined): string {
  return texture ? `${rgb(color)} url(${texture}) center / cover` : rgb(color);
}

const SVG = 'http://www.w3.org/2000/svg';

/** SVG preview of a line type over the given width. */
export function lineTypePreview(lt: LineType, width = 120, height = 14): SVGSVGElement {
  const svg = document.createElementNS(SVG, 'svg');
  svg.setAttribute('width', String(width));
  svg.setAttribute('height', String(height));
  svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
  const mid = height / 2;
  const add = (tag: string, attrs: Record<string, string | number>) => {
    const el = document.createElementNS(SVG, tag);
    for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, String(v));
    el.setAttribute('stroke', '#111');
    el.setAttribute('fill', tag === 'circle' && attrs.r === 0.9 ? '#111' : 'none');
    el.setAttribute('stroke-width', '1');
    svg.appendChild(el);
  };
  if (lt.kind === 'SolidLine' || !(lt.period > 0) || lt.period > 1e6 || !lt.items.length) {
    add('line', { x1: 0, y1: mid, x2: width, y2: mid });
    return svg;
  }
  // paper mm → px: show at least ~3 periods, at most 6 px per mm
  const s = Math.min(6, Math.max(0.5, width / 3 / lt.period));
  const ys = Math.min(1, (height / 2 - 1) / Math.max(lt.height * s, 1e-9)) * s; // vertical fit
  for (let x0 = 0; x0 < width; x0 += lt.period * s) {
    for (const it of lt.items) {
      if (it.t === 'dash') {
        const a = x0 + (it.b ?? 0) * s;
        const len = Math.max((it.l ?? 0) * s, 0.8);
        add('line', { x1: a, y1: mid, x2: a + len, y2: mid });
      } else if (it.t === 'dot') {
        add('circle', { cx: x0 + (it.x ?? 0) * s, cy: mid - (it.y ?? 0) * ys, r: 0.9 });
      } else if (it.t === 'seg' && it.p) {
        add('line', { x1: x0 + it.p[0] * s, y1: mid - it.p[1] * ys, x2: x0 + it.p[2] * s, y2: mid - it.p[3] * ys });
      } else if (it.t === 'circle' && it.p) {
        add('circle', { cx: x0 + it.p[0] * s, cy: mid - it.p[1] * ys, r: Math.max(it.p[2] * ys, 1) });
      } else if (it.t === 'arc' && it.p) {
        const [cx, cy, r, a0, a1] = it.p;
        const pt = (a: number) => [x0 + (cx + r * Math.cos(a)) * s, mid - (cy + r * Math.sin(a)) * ys];
        const [sx, sy] = pt(a0);
        const [ex, ey] = pt(a1);
        const large = Math.abs(a1 - a0) > Math.PI ? 1 : 0;
        add('path', { d: `M ${sx} ${sy} A ${r * s} ${r * ys} 0 ${large} 0 ${ex} ${ey}` });
      } else if (it.t === 'sep') {
        const x = x0 + (it.x ?? 0) * s;
        add('line', { x1: x, y1: mid - lt.height * ys / 2 - 2, x2: x, y2: mid + lt.height * ys / 2 + 2 });
      }
    }
  }
  return svg;
}

type Profile = AttributeCatalogue['profiles'][number];

/**
 * SVG preview of a profile like the icon in Archicad's profile popup: every component filled in the colour of its
 * surface, outlined; arcs as true arcs (angle > 0 = counter-clockwise, y up).
 */
export function profilePreview(pr: Profile, size = 22): SVGSVGElement {
  const svg = document.createElementNS(SVG, 'svg');
  svg.setAttribute('width', String(size));
  svg.setAttribute('height', String(size));
  svg.classList.add('pk-square');
  const pts = pr.parts.flatMap(p => p.contours.flat());
  if (!pts.length) return svg;
  const xs = pts.map(q => q[0]), ys = pts.map(q => q[1]);
  const [x0, x1, y0, y1] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
  const span = Math.max(x1 - x0, y1 - y0, 1e-9);
  // a little margin; arcs may bulge beyond the nodes
  const pad = span * 0.12;
  svg.setAttribute('viewBox', `${x0 - pad} ${-(y1 + pad)} ${span + 2 * pad} ${span + 2 * pad}`);
  const g = document.createElementNS(SVG, 'g');
  g.setAttribute('transform', `translate(${(span - (x1 - x0)) / 2} ${-(span - (y1 - y0)) / 2})`);
  for (const part of pr.parts) {
    let d = '';
    for (const ring of part.contours) {
      d += `M ${ring[0][0]} ${-ring[0][1]} `;
      ring.forEach(([ax, ay, angle], i) => {
        const [bx, by] = ring[(i + 1) % ring.length];
        if (Math.abs(angle) < 1e-9) {
          d += `L ${bx} ${-by} `;
          return;
        }
        const r = Math.hypot(bx - ax, by - ay) / (2 * Math.sin(Math.abs(angle) / 2));
        // y is flipped: counter-clockwise in the model is clockwise on screen (sweep flag 1)
        d += `A ${r} ${r} 0 ${Math.abs(angle) > Math.PI ? 1 : 0} ${angle > 0 ? 1 : 0} ${bx} ${-by} `;
      });
      d += 'Z ';
    }
    const path = document.createElementNS(SVG, 'path');
    path.setAttribute('d', d);
    path.setAttribute('fill', rgb(part.color));
    path.setAttribute('fill-rule', 'evenodd');
    path.setAttribute('stroke', '#111');
    path.setAttribute('stroke-width', String(span / size));
    path.setAttribute('vector-effect', 'non-scaling-stroke');
    g.appendChild(path);
  }
  svg.appendChild(g);
  return svg;
}

