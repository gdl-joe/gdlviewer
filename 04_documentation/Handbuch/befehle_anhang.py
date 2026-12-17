#!/usr/bin/env python3
"""Appendix of the manual: every GDL command the viewer supports, in the categories and the order of
new.selfgdl.de (selfGDL relaunch, content/seiten). The order follows the site (src/lib/site.ts):
'menue', otherwise 100000 + 'reihenfolge', then the name. The state comes from the viewer's code
(server/bin/command-support.php → GdlWeb\\Dev\\CommandSupport), not from a hand-kept list.

    python3 befehle_anhang.py        prints the appendix as text (check before building the manual)
"""

import glob
import json
import os
import pathlib
import re
import subprocess

HERE = pathlib.Path(__file__).parent
SERVER = HERE.parent.parent / 'server'
# pages of the compendium selfGDL.de (Markdown, one per command): SELFGDL_PAGES, else next to this project
SELFGDL = pathlib.Path(os.environ.get('SELFGDL_PAGES') or pathlib.Path(__file__).resolve().parents[3] / 'selfGDL/relaunch/content/seiten')

# groups the viewer does not run at all (properties / migration scripts) or add-ons it does not have
SKIP_GROUPS = {'Eigenschaften Script', 'Rückwärts-Migrations-Script', 'Vorw. Migr. Script',
               'DATA I/O', 'Date Time', 'Filemanager I/O', 'Property', 'XML'}
# pages that describe several keywords or a language element instead of one command
KEYWORDS = {'END_EXIT': ['END', 'EXIT'], 'IF_THEN_ELSE_ENDIF': ['IF'], 'DO_WHILE': ['DO'], 'REPEAT_UNTIL': ['REPEAT'],
            'WHILE_DO_ENDWHILE': ['WHILE'], 'DEL TOP': ['DEL']}
# keywords the interpreter evaluates itself (checked: PRINT PI → 3.14159, PUT 1,2 : PRINT NSP → 2)
OWN = {'PI', 'NSP'}
LANGUAGE = {'Variablen', 'Parameter', 'string', 'numerisch', 'logische', 'ARITHMETIK', 'BEZIEHUNGEN', 'BOOLESCHE',
            'Sichtbarkeit', 'Verlauf', 'Eigenschaft', 'NOT'}
SET_KINDS = {'STYLE', 'MATERIAL', 'FILL', 'LINE_TYPE', 'BUILDING_MATERIAL'}
# inline attribute definitions (server Gdl/InlineAttributes): all kinds; the symbol variants restricted
DEFINE_KINDS = {'MATERIAL', 'MATERIAL_BASED_ON', 'TEXTURE', 'FILL', 'FILLA', 'SYMBOL_FILL', 'EMPTY_FILL', 'SOLID_FILL', 'LINEAR_GRADIENT_FILL',
                'RADIAL_GRADIENT_FILL', 'TRANSLUCENT_FILL', 'IMAGE_FILL', 'LINE_TYPE', 'SYMBOL_LINE'}
DEFINE_PART = {'SYMBOL_FILL': 'Symbol als Bitmuster', 'SYMBOL_LINE': 'als Volllinie',
               'LINEAR_GRADIENT_FILL': 'als Vollfläche', 'RADIAL_GRADIENT_FILL': 'als Vollfläche', 'TRANSLUCENT_FILL': 'als Bitmuster', 'IMAGE_FILL': 'als Bitmuster'}
# keywords inside DEFINE (own pages on new.selfgdl.de)
DEFINE_KEYWORDS = {'FILLTYPES_MASK', 'ADDITIONAL_DATA'}
# variants that run like their base form, extra arguments not evaluated (checked with the interpreter)
LIKE_BASE = {'ADDGROUP': 'Stift und Material neuer Kanten nicht ausgewertet', 'SUBGROUP': 'Stift und Material neuer Kanten nicht ausgewertet',
             'ISECTGROUP': 'Stift und Material neuer Kanten nicht ausgewertet', 'SECT_ATTRS': None}
NOTES_EN = {
    'nur DEFINE STYLE': 'DEFINE STYLE only', 'nicht ausgewertet (Bearbeitungshilfe)': 'not evaluated (editing aid)',
    'nur TEXT-Add-on': 'TEXT add-on only', 'nur ein Teil der Abfragen': 'part of the requests only',
    'Normale wird neu berechnet': 'normal is recalculated', 'Texturprojektion nicht ausgewertet': 'texture projection not evaluated',
    'Texturkoordinaten nicht ausgewertet': 'texture coordinates not evaluated', 'gelesen, nicht ausgewertet': 'read, not evaluated',
    '3D: Umrisse aus der Browserschrift': '3D: outlines from the browser font', 'Breiten aus Arial-Laufweiten': 'widths from Arial metrics',
    'liefert 0': 'returns 0', 'Tabelle + MVO-Objekte': 'table + MVO objects', 'Maske nicht ausgewertet': 'mask not evaluated',
    'Archivierung': 'archiving', 'Debugger': 'debugger', 'Add-on-Bereich': 'add-on scope', 'Migration': 'migration',
    'Add-on-Funktion': 'add-on function', 'nur Fotorendering': 'photo rendering only', 'schneidet nur die Wand': 'cuts the wall only',
    'nur Schnittfenster': 'section window only', 'Stift und Material neuer Kanten nicht ausgewertet': 'pen and material of new edges not evaluated',
    'im 2D; 3D-Kanten nach Flächenwinkel': 'in 2D; 3D edges by face angle',
    'Symbol als Bitmuster': 'symbol as bitmap pattern', 'als Volllinie': 'as a solid line', 'als Vollfläche': 'as a solid fill',
    'als Bitmuster': 'as bitmap pattern', 'SYMBOL_FILL als Bitmuster, SYMBOL_LINE als Volllinie': 'SYMBOL_FILL as bitmap pattern, SYMBOL_LINE as solid line',
}
GROUPS_EN = {
    'Koord-Transf.': 'Coordinate transformations', '2D-Transform.': '2D transformations', '3D-Transform.': '3D transformations',
    '3D-Komplex': '3D complex', 'Transf.-Stack': 'Transformation stack', '2D Elemente': '2D elements', 'Zeichnungselemente': 'Drawing elements',
    'Polygone': 'Polygons', 'Textelemente': 'Text elements', 'Projektionen': 'Projections', 'Eingabesteuerung': 'Input control',
    'Diverse': 'Miscellaneous', '3D Basic': '3D basic', 'Planare': 'Planar', 'Primitive': 'Primitives', 'Schnittbefehle': 'Cutting',
    'Solidbefehle': 'Solid operations', '3D Körper': '3D bodies', 'Grundkörper': 'Basic bodies', 'Prismen': 'Prisms',
    'Komplexe': 'Complex', 'aus Polylinien': 'From polylines', 'Rotationskörper': 'Bodies of revolution', 'NURBS': 'NURBS',
    'Non-Geo Scripte': 'Non-geometric scripts', 'Parameter Script': 'Parameter script', 'UI Script': 'UI script',
    'Funktionen': 'Functions', 'Arithmetische': 'Arithmetic', 'Kreisfunktionen': 'Trigonometric', 'Mathematische': 'Mathematical',
    'Statistische': 'Statistical', 'String': 'String', 'Array': 'Array', 'Binäre': 'Binary', 'Spezial': 'Special',
    'Dictionaries': 'Dictionaries', 'Steuerbefehle': 'Control', 'Programmablauf': 'Program flow', 'Schleifen': 'Loops',
    'Ext. Verbindung': 'External connection', 'Umgebung': 'Environment', 'Attribute': 'Attributes', 'Allgemein': 'General',
    'Linien': 'Lines', 'Schraffuren': 'Fills', 'Materialien': 'Materials', 'Baustoffe': 'Building materials', 'Text': 'Text',
    'erweitert': 'Extended', 'Diverses': 'Miscellaneous', 'Platzhalter': 'Placeholders', 'Ausdrücke': 'Expressions',
    'Operatoren': 'Operators', 'Statuswerte': 'Status codes', 'Pufferspeicher': 'Buffer', 'Addons': 'Add-ons', 'Text I/O': 'Text I/O',
}
LANGUAGE_EN = {'Variablen': 'variables', 'Parameter': 'parameters', 'string': 'string', 'numerisch': 'numeric', 'logische': 'logical',
               'ARITHMETIK': 'arithmetic', 'BEZIEHUNGEN': 'relational', 'BOOLESCHE': 'Boolean', 'Sichtbarkeit': 'visibility',
               'Verlauf': 'contour', 'Eigenschaft': 'property'}
# language pages that are not fully evaluated
LANGUAGE_NOTES = {'Sichtbarkeit': 'im 2D; 3D-Kanten nach Flächenwinkel', 'Eigenschaft': 'gelesen, nicht ausgewertet'}


def _tree():
    nodes = {}
    for path in glob.glob(str(SELFGDL / '**/*.md'), recursive=True):
        rel = os.path.relpath(path, SELFGDL)[:-3]
        # front matter ends at a line of its own "---" (example code may contain "-----" comment rulers)
        m = re.match(r'---[ \t]*\n(.*?)\n---[ \t]*(?:\n|$)', open(path, encoding='utf-8').read(), re.S)
        fm = m.group(1) if m else ''

        def get(k):
            m = re.search(rf'^{k}:[ \t]*(.*)$', fm, re.M)
            v = m.group(1).strip().strip('"').strip("'") if m else None
            return None if v in (None, '', 'null') else v
        pfad = get('pfad') or f'/{rel}/'
        d = os.path.dirname(rel)
        eltern = get('eltern') if re.search(r'^eltern:', fm, re.M) else (f'/{d}/' if d else None)
        menue, rf = get('menue'), get('reihenfolge')
        nodes[pfad] = dict(titel=(get('titel') or get('name') or rel.split('/')[-1]).strip(), name=get('name'), typ=get('typ'),
                           eltern=eltern, key=float(menue) if menue else 100000 + int(rf or 0), children=[], pfad=pfad)
    roots = []
    for n in nodes.values():
        p = nodes.get(n['eltern']) if n['eltern'] else None
        (p['children'] if p else roots).append(n)
    disp = lambda n: (n['name'] or n['titel']).strip()
    for n in list(nodes.values()) + [{'children': roots}]:
        n['children'].sort(key=lambda c: (c['key'], disp(c).lower()))
    return [r for r in roots if r['children'] and r['pfad'] != '/blog/'], disp


def _support():
    out = subprocess.run(['php', str(SERVER / 'bin/command-support.php')], capture_output=True, text=True, check=True).stdout
    return json.loads(out)


def classify(name, s):
    """(state, note): state 'ok', 'part' (restricted), 'none' (no visible effect) or None (not supported)."""
    known = set(s['commands']) | set(s['functions'])
    if name in LANGUAGE:
        note = LANGUAGE_NOTES.get(name)
        return ('part', note) if note else ('ok', None)
    if name in OWN:
        return 'ok', None
    if name in KEYWORDS:
        return ('ok', None) if all(k in known for k in KEYWORDS[name]) else (None, None)
    m = re.match(r'^(?:(SET|DEFINE)[ _])?([A-Z0-9_]+)(?:\{(\d+)\})?$', name.strip().upper())
    if not m:
        return None, None
    prefix, base, suffix = m.group(1), m.group(2), m.group(3)
    if prefix == 'SET':
        return ('ok', None) if base in SET_KINDS else (None, None)
    if prefix == 'DEFINE':
        if base == 'STYLE':
            return ('ok', None) if suffix is None or 2 in s['variants'].get('STYLE', []) else (None, None)
        if base in DEFINE_PART:
            return 'part', DEFINE_PART[base]
        return ('ok', None) if base in DEFINE_KINDS else (None, None)
    if name.strip().upper() in DEFINE_KEYWORDS:
        return 'part', 'gelesen, nicht ausgewertet'
    if base not in known and base not in s['partial'] and base not in s['noEffect']:
        return None, None
    if suffix is not None and int(suffix) not in s['variants'].get(base, []):
        if base not in LIKE_BASE:
            return None, None
        if LIKE_BASE[base] is not None:
            return 'part', LIKE_BASE[base]
    if base in s['noEffect']:
        return 'none', s['noEffect'][base]
    if base in s['partial']:
        return 'part', s['partial'][base]
    return 'ok', None


def appendix():
    """[{title, groups: [{title, items: [(name, state, note)]}]}] in the order of new.selfgdl.de."""
    cats, disp = _tree()
    s = _support()
    out = []
    for c in cats:
        groups = []
        for g in c['children']:
            if g['titel'].strip() in SKIP_GROUPS:
                continue
            items = []

            def walk(n):
                if n['typ'] == 'befehl':
                    state, note = classify(disp(n), s)
                    if state:
                        items.append((disp(n), state, note))
                for ch in n['children']:
                    walk(ch)
            for ch in g['children']:
                walk(ch)
            if items:
                groups.append({'title': g['titel'].strip(), 'items': items})
        if groups:
            out.append({'title': c['titel'].strip(), 'groups': groups})
    return out


def counts():
    """(command pages on new.selfgdl.de, listed, fully, restricted, without effect)"""
    cats, disp = _tree()
    total = 0

    def walk(n):
        nonlocal total
        total += n['typ'] == 'befehl'
        for ch in n['children']:
            walk(ch)
    for c in cats:
        walk(c)
    items = [i for c in appendix() for g in c['groups'] for i in g['items']]
    return total, len(items), sum(i[1] == 'ok' for i in items), sum(i[1] == 'part' for i in items), sum(i[1] == 'none' for i in items)


def missing():
    """selfGDL command pages that the appendix leaves out (for checking)."""
    cats, disp = _tree()
    s = _support()
    out = []

    def walk(n, group):
        if n['typ'] == 'befehl' and classify(disp(n), s)[0] is None:
            out.append(f'{group}: {disp(n)}')
        for ch in n['children']:
            walk(ch, group)
    for c in cats:
        for g in c['children']:
            walk(g, f"{c['titel']} › {g['titel'].strip()}" + (' (Gruppe ausgelassen)' if g['titel'].strip() in SKIP_GROUPS else ''))
    return out


if __name__ == '__main__':
    total = 0
    for c in appendix():
        print(c['title'])
        for g in c['groups']:
            total += len(g['items'])
            print('   ', g['title'], ': ', ' · '.join(n + ('' if st == 'ok' else f' [{st}: {note}]') for n, st, note in g['items']))
    print('\n', total, 'Einträge\n\nNicht im Anhang:')
    print('\n'.join(missing()))
