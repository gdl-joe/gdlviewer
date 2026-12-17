#!/usr/bin/env python3
"""Advance widths of Arial (regular/bold) as fractions of the font size → resources/font-metrics.json.

Used by the server to lay out PARAGRAPH/TEXTBLOCK text (line breaks, TEXTBLOCK_INFO). Only the
widths are stored, no glyph data. Usage: python3 bin/font-metrics.py
"""
import json, os
from fontTools.ttLib import TTFont

SRC = {'regular': '/System/Library/Fonts/Supplemental/Arial.ttf', 'bold': '/System/Library/Fonts/Supplemental/Arial Bold.ttf'}
CHARS = [chr(c) for c in range(32, 127)] + [chr(c) for c in range(160, 256)] + list('€–—‘’‚“”„•…‰‹›™ŒœŠšŽžŸ')
out = {}
for key, path in SRC.items():
    f = TTFont(path)
    em = f['head'].unitsPerEm
    cmap = f.getBestCmap()
    hmtx = f['hmtx']
    out[key] = {ch: round(hmtx[cmap[ord(ch)]][0] / em, 4) for ch in CHARS if ord(ch) in cmap}
    out[key]['_default'] = round(sum(out[key].values()) / len(out[key]), 4)
    os2 = f['OS/2']
    out[key]['_ascent'] = round(os2.sTypoAscender / em, 4)
    out[key]['_descent'] = round(-os2.sTypoDescender / em, 4)
dst = os.path.join(os.path.dirname(__file__), '..', 'resources', 'font-metrics.json')
with open(dst, 'w', encoding='utf-8') as fh:
    json.dump(out, fh, ensure_ascii=False, separators=(',', ':'))
print('→', os.path.normpath(dst), sum(len(v) for v in out.values()), 'Werte')
