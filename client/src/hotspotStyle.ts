// Look of hotspots in 2D and 3D, as in Archicad: static hotspots round and black (white on dark),
// moving (editable) hotspots as pink diamonds, and a check mark cursor over a moving hotspot.

// measured in Archicad 27 (Digital Color Meter: 0.688 / 0.078 / 0.701)
export const HOTSPOT_PINK = '#af14b3';

const check = 'M4 12 L9 17 L20 5';
const svg = `<svg xmlns='http://www.w3.org/2000/svg' width='24' height='24'>`
  + `<path d='${check}' fill='none' stroke='white' stroke-width='5' stroke-linecap='round' stroke-linejoin='round'/>`
  + `<path d='${check}' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/></svg>`;

/** Check mark cursor, active point at the bottom of the tick; `pointer` where custom cursors are not supported. */
export const CHECK_CURSOR = `url("data:image/svg+xml,${encodeURIComponent(svg)}") 9 17, pointer`;
