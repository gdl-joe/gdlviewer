#!/usr/bin/env python3
"""Builds GDL-Viewer_Handbuch_DE.html and GDL-Viewer_Manual_EN.html from one page
description, so both languages keep the same structure. Stylesheet and building blocks come
from handbuch-template.html next to this file.

Then set the links of the table of contents and print each HTML file to PDF (Chromium, headless).
"""

import html
import pathlib
import re

import befehle_anhang

HERE = pathlib.Path(__file__).parent
TEMPLATE = HERE / 'handbuch-template.html'
VERSION = '0.5.9'
DATE = '01.01.2027'
OBJ = 'GDL Viewer'

HEAD = TEMPLATE.read_text(encoding='utf-8').split('<body>')[0]


def T(de, en):
    return {'de': de, 'en': en}


# chapter list: number, title, hint, new?
CHAPTERS = [
    ('01', T('Überblick', 'Overview'), T('Was der Viewer ist, drei Ausführungen', 'What the viewer is, three editions'), False),
    ('02', T('Schnellstart', 'Quick start'), T('Je Ausführung zum ersten Objekt', 'First object, per edition'), False),
    ('03', T('Installation', 'Installation'), T('App, eigener Server, config.json', 'App, own server, config.json'), False),
    ('04', T('Bedienung', 'Using the viewer'), T('Bereiche, Panel, Werkzeuge, Sprache', 'Areas, panel, tools, language'), False),
    ('05', T('Hotspots und Fangpunkte', 'Hotspots and graphical editing'), T('Werte im Grundriss ziehen', 'Drag values in the floor plan'), False),
    ('06', T('Licht und Export', 'Lighting and export'), T('Sonne, Schatten, Spiegelungen, PNG, PDF', 'Sun, shadows, reflections, PNG, PDF'), False),
    ('07', T('Einbetten', 'Embedding'), T('Webseiten, Referenzen, Adressen', 'Web pages, references, addresses'), False),
    ('08', T('Objekte bereitstellen', 'Providing objects'), T('Quellpfade, Sammlungen, Verwaltung', 'Source paths, collections, admin page'), False),
    ('09', T('Live-Vorschau in VS Code', 'Live preview in VS Code'), T('Speichern und sofort sehen', 'Save and see it at once'), True),
    ('10', T('Ordner öffnen', 'Opening a folder'), T('Im Browser, ohne Installation', 'In the browser, nothing to install'), False),
    ('11', T('Grenzen und Meldungen', 'Limits and messages'), T('Was (noch) fehlt', 'What is missing (yet)'), False),
    ('12', T('Auslieferung und Betrieb', 'Deployment and operation'), T('Webpaket, App, Erweiterung, Sicherheit', 'Web package, app, extension, security'), False),
    ('13', T('Kurzreferenz', 'Quick reference'), T('Eine Seite zum Ausdrucken', 'One page to print'), False),
    ('14', T('Glossar', 'Glossary'), T('Begriffe', 'Terms'), False),
    ('15', T('Lieferumfang, Lizenz, Kontakt', 'Scope, licence, contact'), T('Voraussetzungen, AGPL-3.0', 'Requirements, AGPL-3.0'), False),
    ('16', T('Anhang: GDL-Befehle', 'Appendix: GDL commands'), T('Alles, was der Viewer ausführt', 'Everything the viewer runs'), False),
    ('17', T('Versionshistorie und Support', 'Version history and support'), T('Was neu ist', 'What is new'), False),
]
LAST = CHAPTERS[-1][0]
TAB_KEYS = [c[0] for c in CHAPTERS]


def runhead(lang, chap):
    nr, title = chap
    return f'<div class="runhead"><b>{nr} {title.upper()}</b><span>{OBJ} {VERSION}</span></div>'


def tabs(nr):
    cells = []
    for k in TAB_KEYS:
        if k == nr:
            dark = ' dark' if k == LAST else ''
            label = 'HIST' if k == LAST else k
            cells.append(f'<i class="is-active{dark}"><span>{label}</span></i>')
        else:
            cells.append('<i></i>')
    return '<div class="tabs">' + ''.join(cells) + '</div>'


def page(lang, nr, body, foot):
    title = next(c[1][lang] for c in CHAPTERS if c[0] == nr)
    return (f'<section class="page">\n  {tabs(nr)}\n  {runhead(lang, (nr, title))}\n'
            f'  <div class="page__body">\n{body}\n  </div>\n'
            f'  <div class="runfoot"><span>{foot}</span><span class="no"></span></div>\n</section>\n')


def toc_rows(lang, pages):
    """Rows of the contents: the page number of a chapter is the first page whose running head names it."""
    rows = ''
    for nr, title, hint, new in CHAPTERS:
        first = next(i + 1 for i, p in enumerate(pages) if f'<div class="runhead"><b>{nr} ' in p)
        mark = f' <span class="new">{"NEU" if lang == "de" else "NEW"}</span>' if new else ''
        rows += (f'<div class="row"><span class="num">{nr}</span><span class="ttl">{title[lang]}{mark}</span>'
                 f'<span class="hint">{hint[lang]}</span><span class="pg">{first}</span></div>')
    return rows


def newbar(lang, text_de, text_en):
    return (f'<div class="newbar"><span class="new">{"NEU" if lang == "de" else "NEW"} {VERSION}</span>'
            f'<span>{text_de if lang == "de" else text_en}</span></div>')


def box(kind, label, text):
    cls = {'tip': 'box', 'info': 'box box--info', 'warn': 'box box--warn'}[kind]
    return f'<div class="{cls}"><span class="box__label">{label}</span><p>{text}</p></div>'


def fig(src, no, cap, size='', pins=None, items=None):
    cls = 'fig' + (f' fig--{size}' if size else '')
    pin_html = ''.join(f'<span class="cn cn--pin" style="--x:{x};--y:{y}">{n}</span>' for n, x, y in (pins or []))
    items_html = ''.join(f'<div><span class="no">{n}</span> {t}</div>' for n, t in (items or []))
    return (f'<figure class="{cls}"><div class="fig__wrap"><img src="assets/{src}" alt="{re.sub("<[^>]+>", "", cap)}">{pin_html}</div>'
            f'<figcaption class="figcap"><div class="full"><b>{no}</b> · {cap}</div>{items_html}</figcaption></figure>')


def slot(text):
    return f'<figure class="fig fig--slot"><span>{text}</span></figure>'


def table(head, cols, rows, mono_cols=()):
    th = ''.join(f'<th>{c}</th>' for c in cols)
    trs = ''.join('<tr>' + ''.join(f'<td class="mono">{v}</td>' if i in mono_cols else f'<td>{v}</td>' for i, v in enumerate(r)) + '</tr>' for r in rows)
    return f'<div class="tblhead">{head}</div><table><thead><tr>{th}</tr></thead><tbody>{trs}</tbody></table>'


def steps(items):
    return '<div class="steps">' + ''.join(f'<div class="step"><b>{n}</b><div><h4>{h}</h4><p>{p}</p></div></div>' for n, h, p in items) + '</div>'


def cols(left, right):
    return f'<div class="cols"><div class="col">{left}</div><div class="col">{right}</div></div>'


def P(*paras):
    return ''.join(f'<p>{x}</p>' for x in paras)


def bullets(items):
    return '<ul class="bullets">' + ''.join(f'<li>{i}</li>' for i in items) + '</ul>'


def kv(pairs):
    return '<div class="kv">' + ''.join(f'<span>{a}</span><b>{b}</b>' for a, b in pairs) + '</div>'


# ---------------------------------------------------------------- appendix

APPENDIX = befehle_anhang.appendix()
COUNTS = befehle_anhang.counts()
PAGE_MM = 236          # usable height of a page body for tables (checked by handbuch_pdf.py)
FIRST_MM = 156         # on the first appendix page, below title, lead and legend
CHARS = 78             # characters per line in the command column (estimate)


def appendix_pages(lang):
    """Chapter 15: the commands of befehle_anhang.appendix(), one table per category, split over pages."""
    de = lang == 'de'
    L = lambda d, e: d if de else e
    note_of = lambda n: n if de else befehle_anhang.NOTES_EN.get(n, n)

    def item(name, state, note):
        shown = name if de or name not in befehle_anhang.LANGUAGE_EN else befehle_anhang.LANGUAGE_EN[name]
        text = f'<span class="mono">{html.escape(shown)}</span>'
        extra = ''
        if state == 'none':
            extra = L('ohne Wirkung', 'no effect') + (f': {note_of(note)}' if note else '')
        elif state == 'part' and note:
            extra = note_of(note)
        return (text + f' ({html.escape(extra)})' if extra else text), len(shown) + (len(extra) + 3 if extra else 0) + 3

    def row_mm(chars):
        return 5 + 4.96 * max(1, -(-chars // CHARS))

    pages, blocks, budget = [], [], FIRST_MM
    head_mm = 15  # tblhead + table head

    def flush(blocks):
        return ''.join(table(t, [L('GRUPPE', 'GROUP'), L('BEFEHLE', 'COMMANDS')], rows) for t, rows in blocks)
    for cat in APPENDIX:
        title = cat['title'] if de else befehle_anhang.GROUPS_EN.get(cat['title'], cat['title'])
        rows, cont = [], False
        if budget < head_mm + row_mm(CHARS):
            pages.append(flush(blocks)); blocks, budget = [], PAGE_MM
        budget -= head_mm
        for g in cat['groups']:
            cells = [item(*i) for i in g['items']]
            h = row_mm(sum(c[1] for c in cells))
            if h > budget and rows:
                blocks.append((title + (L(' (Fortsetzung)', ' (continued)') if cont else ''), rows))
                pages.append(flush(blocks)); blocks, budget, rows, cont = [], PAGE_MM - head_mm, [], True
            gtitle = g['title'] if de else befehle_anhang.GROUPS_EN.get(g['title'], g['title'])
            rows.append([html.escape(gtitle), ' · '.join(c[0] for c in cells)])
            budget -= h
        blocks.append((title + (L(' (Fortsetzung)', ' (continued)') if cont else ''), rows))
    pages.append(flush(blocks))

    items = [i for c in APPENDIX for g in c['groups'] for i in g['items']]
    n_part = sum(1 for i in items if i[1] == 'part')
    n_none = sum(1 for i in items if i[1] == 'none')
    intro = f'''
    <h2 class="chapter">{L("Unterstützte GDL-Befehle", "Supported GDL commands")}</h2>
    <p class="lead">{L(f"Alle {len(items)} Befehle, Funktionen und Sprachelemente, die der Viewer ausführt — nach den Rubriken und in der Reihenfolge des Kompendiums selfGDL.de. Die Liste entsteht aus dem Code des Viewers, nicht von Hand.",
                       f"All {len(items)} commands, functions and language elements the viewer runs — in the categories and the order of the compendium selfGDL.de. The list is generated from the viewer's code, not by hand.")}</p>
    {P(L("Nicht aufgeführt sind Befehle, die der Viewer noch nicht kennt — er meldet sie als „Befehl unbekannt“ (Kapitel 11). Eigenschaften- und Migrationsskripte führt er nicht aus; von den Add-ons beherrscht er Text I/O und PolyOperations.",
         "Commands the viewer does not know yet are not listed — it reports them as “unknown command” (chapter 11). It does not run property and migration scripts; of the add-ons it handles Text I/O and PolyOperations."))}
    {kv([(f'<span class="mono">NAME</span>', L("vollständig unterstützt", "fully supported")),
         (f'<span class="mono">NAME</span> ({L("Hinweis", "note")})', L(f"eingeschränkt, der Hinweis nennt, was fehlt ({n_part}×)", f"restricted, the note says what is missing ({n_part}×)")),
         (f'<span class="mono">NAME</span> ({L("ohne Wirkung", "no effect")})', L(f"angenommen, ohne sichtbares Ergebnis im Viewer ({n_none}×)", f"accepted, without a visible result in the viewer ({n_none}×)"))])}
'''
    foot = L("16 Anhang · GDL-Befehle", "16 Appendix · GDL commands")
    return [page(lang, '16', (intro if i == 0 else '') + body, foot) for i, body in enumerate(pages)]


# ---------------------------------------------------------------- pages

def build(lang):
    de = lang == 'de'
    L = lambda d, e: d if de else e
    out = []

    # ---- cover
    out.append(f'''<section class="page">
  <div class="cover__top"><span class="wordmark">GDL Viewer</span><span class="cover__kicker">{L("GDL OHNE ARCHICAD", "GDL WITHOUT ARCHICAD")}</span></div>
  <div class="cover__art"><img src="assets/viewer-licht.png" alt="{L("GDL Viewer mit einem Lüftungsrohr", "GDL Viewer showing a roof vent pipe")}"></div>
  <div class="cover__title">
    <div class="cover__label">{L("HANDBUCH FÜR ENTWICKLER UND BETREIBER", "MANUAL FOR DEVELOPERS AND OPERATORS")}</div>
    <h1>{OBJ}</h1>
    <div class="cover__rule"></div>
    <p class="cover__claim">{L("GDL-Objekte im Browser: Der Server interpretiert die Skripte, der Browser zeigt 3D, Grundriss und den nachgebauten Einstellungsdialog — ohne dass ein Skript den Server verlässt.",
                              "GDL objects in the browser: the server interprets the scripts, the browser shows 3D, floor plan and the rebuilt settings dialog — without a single script leaving the server.")}</p>
    <p class="cover__note">{L("Drei Ausführungen: Web-Viewer, Desktop-App GDL Viewer und VS-Code-Erweiterung — Kapitel 01 zeigt, welche wofür gedacht ist. 02 und 04–07 genügen zum Ansehen und Einbetten; 03 und 08–12 richten sich an den, der den Viewer einrichtet, Objekte bereitstellt und betreibt.",
                             "Three editions: web viewer, desktop app GDL Viewer and VS Code extension — chapter 01 shows which one is meant for what. 02 and 04–07 are enough for viewing and embedding; 03 and 08–12 are for whoever sets up the viewer, provides objects and runs it.")}</p>
  </div>
  <dl class="specs">
    <div><dt>VERSION</dt><dd>{VERSION}</dd></div>
    <div><dt>{L("STAND", "DATE")}</dt><dd>{DATE}</dd></div>
    <div><dt>{L("AUSFÜHRUNGEN", "EDITIONS")}</dt><dd>Web · App · VS Code</dd></div>
    <div><dt>{L("LIZENZ", "LICENCE")}</dt><dd>AGPL-3.0</dd></div>
  </dl>
  <div class="newbar"><span class="new">{L("NEU IN", "NEW IN")} {VERSION}</span>
    <span>{L("App: Ordner auf das Fenster ziehen, um ihn als Hauptordner zu verwenden · Rohre mit rundem Querschnitt aus Statuscodes (Türdrücker) · REVOLVE mit Teilwinkel wie Archicad · Knöpfe UI_NEXT/UI_PREV im Dialog.",
             "App: drag a folder onto the window to use it as the main folder · tubes with a round cross-section from status codes (door handles) · REVOLVE with a partial angle as in Archicad · UI_NEXT/UI_PREV buttons in the dialog.")}</span></div>
</section>
''')

    # ---- contents (rows are linked by handbuch_toc_links.py)
    appendix = appendix_pages(lang)
    # page numbers are filled in at the end from the pages themselves (toc_rows)
    rows = '__TOC_ROWS__'
    out.append(f'''<section class="page">
  <div class="runhead"><b>{L("INHALT", "CONTENTS")}</b><span>{OBJ} {VERSION}</span></div>
  <div class="page__body">
    <nav class="toc">{rows}</nav>
  </div>
  <div class="runfoot"><span>{L("Inhalt", "Contents")}</span><span class="no"></span></div>
</section>
''')

    # ---- 01 overview
    out.append(page(lang, '01', f'''
    <h2 class="chapter">{L("Archicad-Objekte im Browser", "Archicad objects in the browser")}</h2>
    <p class="lead">{L("Der GDL Viewer ist ein Nachbau des früheren GDL WebControl von Graphisoft — mit einem eigenen GDL-Interpreter, der auf dem Webserver läuft.",
                      "The GDL Viewer re-creates Graphisoft's former GDL WebControl — with its own GDL interpreter running on the web server.")}</p>
    {cols(P(L("Der Server liest Master-, Parameter-, 2D-, 3D- und Interface-Skript eines Objekts und führt sie aus wie Archicad: Parameterwerte, Werteliste, Makroaufrufe, Attribute aus der Archicad-27-Standardvorlage.",
              "The server reads the master, parameter, 2D, 3D and interface script of an object and runs them the way Archicad does: parameter values, value lists, macro calls, attributes from the Archicad 27 standard template."),
            L("Der Browser erhält nur das <strong>Ergebnis</strong>: Körper für das 3D-Fenster, Linien und Schraffuren für den Grundriss und eine Beschreibung des Einstellungsdialogs. GDL-Quelltext und GSM-Dateien verlassen den Server nie.",
              "The browser only receives the <strong>result</strong>: bodies for the 3D window, lines and fills for the floor plan and a description of the settings dialog. GDL source code and GSM files never leave the server.")),
           P(L("Daraus ergeben sich drei Einsatzwege, je einer Ausführung (nächste Seite). <strong>Vorschau</strong>: Webseiten und GDL-Referenzen wie selfGDL.de zeigen ein Objekt, das der Besucher einstellen kann. <strong>Ansehen</strong>: Die App GDL Viewer zeigt eigene Bibliotheken ohne Archicad. <strong>Entwicklung</strong>: In VS Code zeigt die Live-Vorschau jedes gespeicherte Skript sofort.",
              "This gives three uses, one per edition (next page). <strong>Preview</strong>: web pages and GDL references such as selfGDL.de show an object that visitors can adjust. <strong>Viewing</strong>: the app GDL Viewer shows your own libraries without Archicad. <strong>Development</strong>: in VS Code the live preview shows every saved script at once."),
             L("Maßstab für das Verhalten sind Messungen in Archicad 27, nicht die Dokumentation — mit dieser Version werden die Prüfobjekte gemessen. Befehle neuerer Versionen, die der Viewer nicht kennt, meldet er als „Befehl unbekannt“ (Kapitel 11).",
               "The reference for its behaviour are measurements in Archicad 27, not the documentation — the test objects are measured with this version. Commands of newer versions the viewer does not know are reported as “unknown command” (chapter 11)."))) }
    {fig("viewer-uebersicht.png", "Abb. 01.1" if de else "Fig. 01.1", L("Lüftungsrohr im Viewer: links der nachgebaute Einstellungsdialog, rechts das 3D-Modell.", "Roof vent pipe in the viewer: the rebuilt settings dialog on the left, the 3D model on the right."))}
''', L("01 Überblick · Archicad-Objekte im Browser", "01 Overview · Archicad objects in the browser")))
    out.append(page(lang, '01', f'''
    <h2 class="chapter">{L("Drei Ausführungen, ein Interpreter", "Three editions, one interpreter")}</h2>
    <p class="lead">{L("Alle drei rechnen mit demselben PHP-Interpreter und zeigen dieselbe Oberfläche. Sie unterscheiden sich darin, wo der Server läuft und woher die Objekte kommen.",
                      "All three calculate with the same PHP interpreter and show the same interface. They differ in where the server runs and where the objects come from.")}</p>
    {table(L("AUSFÜHRUNGEN", "EDITIONS"), ["", L("WEB-VIEWER", "WEB VIEWER"), "GDL VIEWER (APP)", L("VS-CODE-ERWEITERUNG", "VS CODE EXTENSION")], [
        (L("Für wen", "For whom"), L("Besucher von Webseiten und Referenzen", "Visitors of web pages and references"), L("Anwender, die eigene Bibliotheken ansehen", "Users viewing their own libraries"), L("GDL-Entwickler beim Programmieren", "GDL developers while programming")),
        (L("Läuft auf", "Runs on"), L("Webserver mit PHP 8.3–8.5, z. B. viewer.example.com", "Web server with PHP 8.3–8.5, e.g. viewer.example.com"), L("macOS ab 13 (Apple Silicon, Intel), Windows 10/11 (64 Bit)", "macOS 13 or later (Apple Silicon, Intel), Windows 10/11 (64-bit)"), L("VS Code ab 1.85 unter macOS und Windows", "VS Code 1.85 or later on macOS and Windows")),
        ("Installation", L("keine — Browser genügt", "none — a browser is enough"), L("DMG bzw. Setup, PHP eingebaut", "DMG or setup, PHP built in"), L("VSIX je Plattform, PHP eingebaut", "VSIX per platform, PHP built in")),
        (L("Objekte aus", "Objects from"), L("Sammlungen im Ordner <span class=\"mono\">bibliothek/</span> des Servers", "Collections in the server's <span class=\"mono\">bibliothek/</span> folder"), L("einem Hauptordner auf dem eigenen Rechner", "a main folder on your own computer"), L("dem Quellordner des Projekts", "the project's source folder")),
        ("Formate", L("Quellordner, HSF, Library-XML", "Source folders, HSF, library XML"), L("dazu GSM, LCF und .libpack, wenn Archicad installiert ist", "plus GSM, LCF and .libpack if Archicad is installed"), L("Quellordner (<span class=\"mono\">02_source</span>), HSF", "Source folders (<span class=\"mono\">02_source</span>), HSF")),
        (L("Verwaltung", "Admin page"), L("<span class=\"mono\">admin.html</span> mit Passwort", "<span class=\"mono\">admin.html</span> with password"), L("„Sammlungen verwalten“ (⌘2), ohne Passwort", "“Manage collections” (⌘2), no password"), "—"),
        (L("Texturen", "Textures"), L("Archicad 27, mitgeliefert", "Archicad 27, included"), L("Archicad 27, mitgeliefert", "Archicad 27, included"), L("Archicad 27, mitgeliefert", "Archicad 27, included")),
        (L("Kapitel", "Chapters"), "07, 08, 12", "03, 08, 12", "09, 12"),
    ])}
    {box('info', "INFO", L("Oberfläche und Meldungen gibt es in allen drei Ausführungen auf Deutsch und Englisch (Kapitel 04). Die eigene Installation mit Herd oder MAMP (Kapitel 03) entspricht dem Web-Viewer auf dem eigenen Rechner — für den, der Pakete baut oder am Viewer selbst arbeitet.",
                           "Interface and messages are available in German and English in all three editions (chapter 04). Your own installation with Herd or MAMP (chapter 03) is the web viewer on your own computer — for whoever builds packages or works on the viewer itself."))}
''', L("Weiter mit 02 Schnellstart →", "Next: 02 Quick start →")))

    # ---- 02 quick start
    out.append(page(lang, '02', f'''
    <h2 class="chapter">{L("Je Ausführung zum ersten Objekt", "First object, per edition")}</h2>
    {steps([
        (1, L("App installieren", "Install the app"), L("macOS: DMG öffnen, GDL Viewer in den Ordner Programme ziehen. Windows: Setup ausführen. Server und PHP sind eingebaut.", "macOS: open the DMG, drag GDL Viewer into the Applications folder. Windows: run the setup. Server and PHP are built in.")),
        (2, L("Hauptordner wählen", "Choose the main folder"), L("Beim ersten Start fragt die App danach; jeder Unterordner wird eine Sammlung (Kapitel 03). Später: Datei → Hauptordner wählen (⌘O) oder Knopf <strong>Öffnen</strong>.", "On first start the app asks for it; every subfolder becomes a collection (chapter 03). Later: File → Choose main folder (⌘O) or the <strong>Open</strong> button.")),
        (3, L("Objekt wählen", "Choose an object"), L("Unter <strong>Objekt wählen</strong> oben im Panel, nach Sammlungen gruppiert, als Liste oder Baum. Makros erscheinen dort nicht.", "Under <strong>Choose object</strong> at the top of the panel, grouped by collection, as a list or a tree. Macros do not appear there.")),
        (4, L("Einstellen und drehen", "Adjust and rotate"), L("Werte im Dialog ändern; das Modell rechnet sofort neu. Maus: drehen, Rad: zoomen, rechte Taste: verschieben.", "Change values in the dialog; the model recalculates at once. Mouse: rotate, wheel: zoom, right button: pan.")),
    ])}
    {fig(L("viewer-app.png", "viewer-app-en.png"), "Abb. 02.1" if de else "Fig. 02.1", L("Die App: über der Auswahl „Objekt wählen“, daneben „Öffnen“ für den Hauptordner.", "The app: “Choose object” above the selection, next to it “Open” for the main folder."), 'half')}
    {table(L("DIE ANDEREN AUSFÜHRUNGEN", "THE OTHER EDITIONS"), [L("AUSFÜHRUNG", "EDITION"), L("SO GEHT ES LOS", "HOW TO START")], [
        ("Web-Viewer", L("Adresse im Browser öffnen, z. B. <span class=\"mono\">https://viewer.example.com</span>; eingebettet erscheint er direkt auf der Seite (Kapitel 07).", "Open the address in the browser, e.g. <span class=\"mono\">https://viewer.example.com</span>; embedded it appears right on the page (chapter 07).")),
        ("VS Code", L("VSIX installieren, eine <span class=\"mono\">.gdl</span>-Datei öffnen, Auge-Symbol oben rechts (Kapitel 09).", "Install the VSIX, open a <span class=\"mono\">.gdl</span> file, eye icon at the top right (chapter 09).")),
        (L("Eigener Server", "Own server"), L("Herd oder MAMP, <span class=\"mono\">composer install</span>, <span class=\"mono\">npm run build</span> (Kapitel 03).", "Herd or MAMP, <span class=\"mono\">composer install</span>, <span class=\"mono\">npm run build</span> (chapter 03).")),
    ])}
''', L("Weiter mit 03 Installation →", "Next: 03 Installation →")))

    # ---- 03 installation (3 pages: app, own server, config.json)
    out.append(page(lang, '03', f'''
    <h2 class="chapter">{L("Die App GDL Viewer", "The app GDL Viewer")}</h2>
    {newbar(lang, "Hauptordner auch per Drag & Drop.", "Main folder by drag and drop too.")}
    <p class="lead">{L("Die App bringt Server, Oberfläche und ein eigenes PHP mit. Sie liest die Bibliotheken aus einem <strong>Hauptordner</strong> auf dem eigenen Rechner und verändert dort nichts. Gewählt wird er mit Datei → Hauptordner wählen (⌘O), dem Knopf <strong>Öffnen</strong> oder indem man einen Ordner auf das Fenster zieht — nach einer Rückfrage liest die App ihn ein.",
                      "The app brings its own server, interface and PHP. It reads the libraries from a <strong>main folder</strong> on your own computer and changes nothing there. It is chosen with File → Choose main folder (⌘O), the <strong>Open</strong> button or by dragging a folder onto the window — after a question the app reads it.")}</p>
    {table(L("VOM HAUPTORDNER ZU DEN SAMMLUNGEN", "FROM THE MAIN FOLDER TO THE COLLECTIONS"), [L("IM HAUPTORDNER", "IN THE MAIN FOLDER"), L("WIRD ZU", "BECOMES")], [
        (L("Er ist ein Projekt (<span class=\"mono\">.project</span>) oder enthält selbst Objekte, z. B. ein <span class=\"mono\">02_source</span>", "It is a project (<span class=\"mono\">.project</span>) or holds objects itself, e.g. a <span class=\"mono\">02_source</span>"), L("eine Sammlung", "one collection")),
        (L("Sonst: jeder Unterordner mit Inhalt", "Otherwise: every subfolder with content"), L("je eine Sammlung; ein <span class=\"mono\">.project</span>-Ordner wird als Projekt gelesen", "one collection each; a <span class=\"mono\">.project</span> folder is read as a project")),
        (L("Name beginnt mit <span class=\"mono\">_</span> oder <span class=\"mono\">.</span>", "Name begins with <span class=\"mono\">_</span> or <span class=\"mono\">.</span>"), L("nichts — ausgelassen (<span class=\"mono\">_convert</span>, <span class=\"mono\">_gesichert</span> …)", "nothing — skipped (<span class=\"mono\">_convert</span>, <span class=\"mono\">_gesichert</span> …)")),
        (L("Container <span class=\"mono\">.lcf</span>, Paket <span class=\"mono\">.libpack</span>", "Container <span class=\"mono\">.lcf</span>, package <span class=\"mono\">.libpack</span>"), L("eine Sammlung, ausgepackt mit dem LP_XMLConverter. Die Pakete, die ein <span class=\"mono\">.libpack</span> laut <span class=\"mono\">package.info</span> braucht, kommen aus dem Hauptordner, sonst aus Archicad — unsichtbar, nur für ihre Makros; Namen und Texte in der Sprache des Viewers", "one collection, unpacked with the LP_XMLConverter. The packages a <span class=\"mono\">.libpack</span> needs according to its <span class=\"mono\">package.info</span> come from the main folder, else from Archicad — invisible, only for their macros; names and texts in the viewer's language")),
        (L("GSM ohne Quelle", "GSM without a source"), L("umgewandelt mit dem LP_XMLConverter; ohne Converter übergangen", "converted with the LP_XMLConverter; skipped without a converter")),
    ])}
    {cols(P(L("<strong>Einlesen:</strong> Beim ersten Mal zeigen Titelleiste und Programmsymbol den Fortschritt, die Objektwahl füllt sich nach und nach. Danach prüft die App alle 30 Sekunden auf Änderungen und liest nur Geändertes neu; die Titelleiste nennt es — Ansicht → Neu laden zeigt den neuen Stand.",
              "<strong>Reading:</strong> the first time, title bar and program icon show the progress, the object choice fills up step by step. After that the app checks for changes every 30 seconds and reads only what changed; the title bar names it — View → Reload shows the new state.")),
          P(L("<strong>Texturen:</strong> Die Bilder der Archicad-27-Materialien liefert die App mit (Erlaubnis von Graphisoft, Kapitel 15). Zusätzlich sucht sie beim Start im installierten Archicad. Der erste Lauf dauert rund 25 Sekunden, danach geht es sofort; Datei → Texturen aus Archicad übernehmen sucht erneut.",
              "<strong>Textures:</strong> the app comes with the pictures of the Archicad 27 surfaces (Graphisoft's permission, chapter 15). It also searches the installed Archicad at start-up. The first run takes about 25 seconds, after that it is instant; File → Take textures from Archicad searches again.")))}
    {box('info', "INFO", L("Der <strong>Datenordner</strong> der App (Hilfe → Datenordner der App zeigen) hält Einstellungen, eingelesene Objekte und Texturen: unter macOS <span class=\"mono\">~/Library/Application Support/GDL Viewer</span>, unter Windows <span class=\"mono\">%APPDATA%\\GDL Viewer</span>. Der Hauptordner selbst wird nur gelesen. Den <strong>LP_XMLConverter</strong> nimmt die App aus dem installierten Archicad. Ohne Archicad gibt es ihn kostenlos unter <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>, wählbar unter Einstellungen → LP_XMLConverter. Er liegt nicht bei: Graphisoft erlaubt keine Weitergabe.",
                           "The app's <strong>data folder</strong> (Help → Show the app’s data folder) holds settings, objects already read and textures: on macOS <span class=\"mono\">~/Library/Application Support/GDL Viewer</span>, on Windows <span class=\"mono\">%APPDATA%\\GDL Viewer</span>. The main folder itself is only read. The app takes the <strong>LP_XMLConverter</strong> from the installed Archicad. Without Archicad it is free of charge at <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>, to be chosen under Settings → LP_XMLConverter. It is not shipped: Graphisoft does not allow passing it on."))}
''', L("03 Installation · App", "03 Installation · app")))
    out.append(page(lang, '03', f'''
    <h2 class="chapter">{L("Eigener Server: Herd oder MAMP", "Own server: Herd or MAMP")}</h2>
    <p class="lead">{L("Für die eigene Arbeit läuft der Viewer ohne Internet auf dem eigenen Rechner. Er liest die Bibliotheken aus den Ordnern, die in der Datei <span class=\"mono\">config.json</span> stehen — ein Import von Hand entfällt.",
                      "For your own work the viewer runs on your own computer without the internet. It reads the libraries from the folders listed in the file <span class=\"mono\">config.json</span> — no import by hand.")}</p>
    {steps([
        (1, L("Voraussetzungen", "Requirements"), L("macOS 12 oder neuer (das verlangen Herd und das aktuelle MAMP), Herd oder MAMP mit PHP ab 8.3. Windows ist noch nicht geprüft.", "macOS 12 or later (required by Herd and the current MAMP), Herd or MAMP with PHP 8.3 or later. Windows has not been tested yet.")),
        (2, L("Paket entpacken, anmelden", "Unpack, register"), L("<span class=\"mono\">GDL-Viewer-…-offline.zip</span> ist fertig gebaut. Herd: im Ordner <span class=\"mono\">server</span> <span class=\"mono\">herd link gdl-viewer</span>; MAMP: Dokumentstamm <span class=\"mono\">server/public</span>. Aus dem Quellcode: Composer, Node.js ab 20.", "<span class=\"mono\">GDL-Viewer-…-offline.zip</span> comes ready built. Herd: in the <span class=\"mono\">server</span> folder <span class=\"mono\">herd link gdl-viewer</span>; MAMP: document root <span class=\"mono\">server/public</span>. From the source code: Composer, Node.js 20 or later.")),
        (3, L("Quellen eintragen", "Enter the sources"), L("<span class=\"mono\">server/config.example.json</span> als <span class=\"mono\">server/config.json</span> kopieren und unter <span class=\"mono\">sources</span> die Ordner mit den Bibliotheken eintragen.", "Copy <span class=\"mono\">server/config.example.json</span> to <span class=\"mono\">server/config.json</span> and list the folders with the libraries under <span class=\"mono\">sources</span>.")),
        (4, L("Browser öffnen", "Open the browser"), L("Die Bibliotheken erscheinen in der Objektauswahl. Gespeicherte Änderungen liest der Viewer nach wenigen Sekunden von selbst ein.", "The libraries appear in the object choice. The viewer reads saved changes on its own within a few seconds.")),
    ])}
    {fig("viewer-baum.png", "Abb. 03.1" if de else "Fig. 03.1", L("Objektauswahl als Baum: Bibliothek → Ordner → Objekt mit Vorschaubild.", "Object choice as a tree: library → folder → object with its preview picture."), '')}
    {P(L("Die Objektauswahl zeigt die Bibliotheken als Liste oder als <strong>Baum</strong>: Bibliothek, Ordner wie in der Quelle, Objekt mit seinem Vorschaubild aus der Bibliothek. Objekte ohne Vorschaubild bekommen ein neutrales Symbol. Die Suche gilt für beide Ansichten.",
                     "The object choice shows the libraries as a list or as a <strong>tree</strong>: library, folders as in the source, object with its preview picture from the library. Objects without a preview picture get a neutral symbol. The search works in both views."))}
    {box('tip', L("TIPP", "TIP"), L("<span class=\"mono\">php bin/sync-sources.php --liste</span> zeigt, welche Bibliotheken der Viewer aus den Einträgen bildet; ohne <span class=\"mono\">--liste</span> liest er sofort ein, was sich geändert hat.", "<span class=\"mono\">php bin/sync-sources.php --liste</span> shows which libraries the viewer makes of the entries; without <span class=\"mono\">--liste</span> it reads at once what has changed."))}
''', L("03 Installation · eigener Server", "03 Installation · own server")))
    out.append(page(lang, '03', f'''
    <h2 class="chapter">{L("Die Datei config.json", "The file config.json")}</h2>
    <p class="lead">{L("Sie liegt im Ordner <span class=\"mono\">server</span>, außerhalb des Webroots, und gehört nicht ins Paket für Dritte. Relative Pfade gelten ab <span class=\"mono\">server</span>, <span class=\"mono\">~/</span> ist der Benutzerordner.",
                      "It sits in the <span class=\"mono\">server</span> folder, outside the web root, and is not part of a package for others. Relative paths start from <span class=\"mono\">server</span>, <span class=\"mono\">~/</span> is the user folder.")}</p>
    {table(L("EINTRÄGE", "ENTRIES"), [L("EINTRAG", "ENTRY"), L("BEDEUTUNG", "MEANING")], [
        ("sources", L("Liste der Quellen: <span class=\"mono\">path</span>, dazu wahlweise <span class=\"mono\">id</span>, <span class=\"mono\">title</span>, <span class=\"mono\">openSource</span> (Meldungen mit Zeilen), <span class=\"mono\">exclude</span> (Ordner auslassen), <span class=\"mono\">pictures</span> (fehlende Makrobilder, Kapitel 08)", "List of sources: <span class=\"mono\">path</span>, optionally <span class=\"mono\">id</span>, <span class=\"mono\">title</span>, <span class=\"mono\">openSource</span> (messages with lines), <span class=\"mono\">exclude</span> (skip folders), <span class=\"mono\">pictures</span> (missing macro pictures, chapter 08)")),
        ("autoSync", L("Sekunden zwischen zwei Prüfungen auf Änderungen, z. B. 2; 0 = nur von Hand", "Seconds between two checks for changes, e.g. 2; 0 = by hand only")),
        ("converter", L("Pfad zum LP_XMLConverter (kostenlos unter <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>); sonst <span class=\"mono\">LP_XMLCONVERTER</span> oder das neueste installierte Archicad", "Path to the LP_XMLConverter (free at <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>); otherwise <span class=\"mono\">LP_XMLCONVERTER</span> or the newest installed Archicad")),
        ("upload", L("„Öffnen“ im Browser an oder aus (Kapitel 10)", "“Open” in the browser on or off (chapter 10)")),
        ("embed · package", L("Seiten, die den Viewer einbetten dürfen · Name des Upload-Pakets (Kapitel 12)", "Sites that may embed the viewer · name of the upload package (chapter 12)")),
        ("library", L("Hauptordner der Sammlungen (Kapitel 08); Vorgabe <span class=\"mono\">server/bibliothek</span>", "Main folder of the collections (chapter 08); default <span class=\"mono\">server/bibliothek</span>")),
        ("admin", L("Verwaltung: <span class=\"mono\">{\"password\": \"…\"}</span> mit dem Hash aus <span class=\"mono\">bin/admin-password.php</span>, oder <span class=\"mono\">{\"local\": true}</span> — ohne Passwort, nur von diesem Rechner", "Admin page: <span class=\"mono\">{\"password\": \"…\"}</span> with the hash from <span class=\"mono\">bin/admin-password.php</span>, or <span class=\"mono\">{\"local\": true}</span> — no password, from this computer only")),
        ("live", L("Was das Paket-Skript in die config.json des Webservers übernimmt, z. B. <span class=\"mono\">admin</span> mit dem Passwort (Kapitel 12)", "What the package script takes over into the web server's config.json, e.g. <span class=\"mono\">admin</span> with the password (chapter 12)")),
    ], mono_cols=(0,))}
    {table(L("WAS EIN PFAD SEIN KANN", "WHAT A PATH CAN BE"), [L("PFAD", "PATH"), L("ERKANNT AN · ERGEBNIS", "RECOGNISED BY · RESULT")], [
        (L("Projektordner", "Project folder"), L("Bibliotheksordner <span class=\"mono\">01_gsms</span> und Quellordner <span class=\"mono\">02_source</span> · eine Bibliothek", "library folder <span class=\"mono\">01_gsms</span> and source folder <span class=\"mono\">02_source</span> · one library")),
        (L("Ordner mit Projekten", "Folder of projects"), L("Unterordner sind Projektordner · je Projekt eine Bibliothek", "subfolders are project folders · one library per project")),
        (L("Beliebiger Ordner", "Any folder"), L("Quellordner (<span class=\"mono\">Parameters.xml</span>), HSF (<span class=\"mono\">libpartdata.xml</span>), Library-XML (<span class=\"mono\">&lt;Symbol&gt;</span>), GSM oder ZIP · eine Bibliothek, Unterordner als Ordner im Baum", "source folders (<span class=\"mono\">Parameters.xml</span>), HSF (<span class=\"mono\">libpartdata.xml</span>), library XML (<span class=\"mono\">&lt;Symbol&gt;</span>), GSM or ZIP · one library, subfolders as folders in the tree")),
    ])}
    {box('warn', L("ATTRIBUTTABELLE", "ATTRIBUTE TABLE"), L("Mitgeliefert mit Erlaubnis von Graphisoft (NOTICE.md): die Standardattribute von Archicad 27 (<span class=\"mono\">resources/attributes-ac27.json</span>) und ihre Texturen (<span class=\"mono\">public/textures/</span>). Eine eigene Tabelle in <span class=\"mono\">storage/attributes/</span> hat Vorrang: Attribute als XML exportieren, dann <span class=\"mono\">php bin/import-attributes.php &lt;export.xml&gt; ac27-standard \"&lt;Stiftsatz&gt;\"</span>.",
                                                                "Included with Graphisoft's permission (NOTICE.md): the Archicad 27 standard attributes (<span class=\"mono\">resources/attributes-ac27.json</span>) and their textures (<span class=\"mono\">public/textures/</span>). A table of your own in <span class=\"mono\">storage/attributes/</span> wins: export the attributes as XML, then <span class=\"mono\">php bin/import-attributes.php &lt;export.xml&gt; ac27-standard \"&lt;pen set&gt;\"</span>."))}
''', L("Weiter mit 04 Bedienung →", "Next: 04 Using the viewer →")))

    # ---- 04 operation (2 pages) — interface "Fokus" (Claude Design, 2026-10-08)
    out.append(page(lang, '04', f'''
    <h2 class="chapter">{L("Die Oberfläche", "The interface")}</h2>
    <p class="lead">{L("Links die Bereiche, daneben das Panel mit dem Einstellungsdialog, rechts die Ansicht mit schwebenden Werkzeugen. Alles, was Archicad im Einstellungsdialog zeigt, erscheint im Panel — Seiten, Bilder, Auswahllisten.", "Areas on the left, next to them the panel with the settings dialog, the view with floating tools on the right. Everything Archicad shows in the settings dialog appears in the panel — pages, pictures, pop-up lists.")}</p>
    {fig("viewer-uebersicht.png", "Abb. 04.1" if de else "Fig. 04.1", L("Bedienelemente des Viewers.", "Controls of the viewer."), 'tall',
         pins=[(1, '5.6%', '8%'), (2, '36%', '3%'), (3, '34%', '14.5%'), (4, '41.5%', '25%'), (5, '55.5%', '4%'), (6, '89.5%', '8%'), (7, '95%', '93%'), (8, '52%', '98.4%')],
         items=[(1, L("Bereiche: Oberfläche, Parameter, Hinweise, Verlauf, Info", "Areas: interface, parameters, hints, history, info")),
                (2, L("Objekt wählen (Liste oder Baum, mit Suche) · Öffnen: im Browser ein Ordner, in der App der Hauptordner · Panel einklappen", "Choose object (list or tree, with search) · Open: a folder in the browser, the main folder in the app · fold the panel")),
                (3, L("Seiten wie in Archicad: zurück, weiter, übergeordnete Seite, Seitenliste · Vorgabewerte", "Pages as in Archicad: back, forward, parent page, page list · defaults")),
                (4, L("Einstellungsdialog aus dem Interface-Skript", "Settings dialog from the interface script")),
                (5, L("Rückgängig, 3D / Grundriss, Schnitt, Lage, Einpassen, Export", "Undo, 3D / floor plan, section, position, fit, export")),
                (6, L("Anzeige: Wand, Hotspots, Bemaßung, Licht", "Display: wall, hotspots, dimensions, light")),
                (7, L("Vergrößern, verkleinern", "Zoom in, zoom out")),
                (8, L("Statusleiste: Körper, Rechenzeit, Hinweise", "Status bar: bodies, calculation time, hints"))])}
''', L("04 Bedienung · Überblick", "04 Using the viewer · overview")))
    out.append(page(lang, '04', f'''
    <h2 class="chapter">{L("Bereiche und Werkzeuge", "Areas and tools")}</h2>
    {table(L("BEREICHE (LINKE LEISTE)", "AREAS (LEFT BAR)"), [L("BEREICH", "AREA"), L("INHALT", "CONTENT")], [
        (L("Oberfläche", "Interface"), L("Nachbau des Interface-Skripts: Seiten mit ◀ ▶, Sprung zur übergeordneten Seite und Seitenliste, Vorgabewerte; Schriften wie in Archicad; Attributauswahl mit Schraffur-, Textur- und Profilvorschau.", "Rebuilt interface script: pages with ◀ ▶, jump to the parent page and page list, defaults; fonts as in Archicad; attribute choice with fill, texture and profile preview.")),
        ("Parameter", L("Alle Parameter als Tabelle; Suche (Taste /), Filter „Geändert“, Vorgabewerte daneben und einzeln zurücksetzen.", "All parameters as a table; search (key /), filter “changed”, defaults beside the values and reset one by one.")),
        (L("Hinweise", "Hints"), L("Fehler, Warnungen und <span class=\"mono\">PRINT</span> mit Skript und Zeile — nur bei offenen Quellen.", "Errors, warnings and <span class=\"mono\">PRINT</span> with script and line — only for open sources.")),
        (L("Verlauf", "History"), L("Jede Änderung mit Uhrzeit, alt → neu; Rückgängig stellt den ganzen Stand davor wieder her.", "Every change with its time, old → new; undo restores the whole state before it.")),
        ("Info", L("Name, Bibliothek, Subtyp, Skripte; vom Objekt geschriebene Dateien (Text-Add-on) zum Herunterladen.", "Name, library, subtype, scripts; files written by the object (text add-on) for download.")),
    ])}
    {table(L("WERKZEUGE (ANSICHT)", "TOOLS (VIEW)"), [L("ELEMENT", "ELEMENT"), L("WIRKUNG", "EFFECT")], [
        ("3D / " + L("Grundriss", "Floor plan"), L("Ansicht umschalten; Startansicht automatisch: 3D, ohne Körper der Grundriss.", "Switch the view; first view chosen automatically: 3D, without bodies the floor plan.")),
        (L("Schnitt", "Section"), L("Waagerechter und senkrechter Live-Schnitt im 3D; Ebene am Pfeil ziehen.", "Horizontal and vertical live section in 3D; drag the plane by its arrow.")),
        (L("Lage, Wandaufbau", "Position, wall build-up"), L("Nur Türen und Fenster: gespiegelt, gedreht, Anschlagseite, Brüstungshöhe · sieben Wandaufbauten.", "Doors and windows only: mirrored, rotated, reveal side, sill height · seven wall build-ups.")),
        (L("Einpassen · Export", "Fit · Export"), L("Auf das Objekt zoomen · Bilder, PDF, 3D-Dateien, Link zur Konfiguration (Kapitel 06).", "Zoom to the object · images, PDF, 3D files, link to the configuration (chapter 06).")),
        (L("Wand · Hotspots", "Wall · Hotspots"), L("Wandstück ein/aus · Fangpunkte zeigen, pinke ziehen (Kapitel 05).", "Wall piece on/off · show hotspots, drag pink ones (chapter 05).")),
        (L("Bemaßung · Licht", "Dimensions · Light"), L("Türen/Fenster A × B, sonst Hüllquader, auch im Grundriss · Sonne, Schatten (Kapitel 06).", "Doors/windows A × B, otherwise the bounding box, also in the floor plan · sun, shadows (chapter 06).")),
    ])}
    {box('info', "INFO", L("Hell/Dunkel, Tastaturkürzel und das Anwenderhandbuch (Buch-Symbol) stehen unten in der linken Leiste; Kanten im 3D und die <strong>Sprache</strong> unter dem Zahnrad. Beim ersten Aufruf folgt die Sprache dem Browser, <span class=\"mono\">?lang=en</span> legt sie fest. Meldungen des Interpreters erscheinen übersetzt; Texte der Objekte und <span class=\"mono\">PRINT</span> bleiben, wie sie sind. Objekt-Dialog und Grundriss bleiben in beiden Themen hell wie in Archicad.", "Light/dark, keyboard shortcuts and the user manual (book icon) are at the bottom of the left bar; 3D edges and the <strong>language</strong> under the gear. On the first visit the language follows the browser, <span class=\"mono\">?lang=en</span> fixes it. Messages of the interpreter are translated; texts of the objects and <span class=\"mono\">PRINT</span> stay as they are. Object dialog and floor plan stay light in both themes, as in Archicad."))}
''', L("04 Bedienung · Fortsetzung", "04 Using the viewer · continued")))

    # ---- 05 hotspots
    out.append(page(lang, '05', f'''
    <h2 class="chapter">{L("Werte im Grundriss ziehen", "Dragging values in the floor plan")}</h2>
    {cols(P(L("Mit <strong>Hotspots</strong> im Anzeige-Stack rechts oben (Taste H) erscheinen die Fangpunkte des Objekts — wie in Archicad: gewöhnliche Fangpunkte <strong>rund und schwarz</strong>, Fangpunkte, die einen Parameter steuern, als <strong>pinke Raute</strong>. Über einem solchen Punkt wird der Mauszeiger zum Häkchen.",
              "With <strong>Hotspots</strong> in the display stack at the top right (key H) the object's hotspots appear — as in Archicad: plain snap points <strong>round and black</strong>, points that control a parameter as a <strong>pink diamond</strong>. Over such a point the pointer turns into a check mark."),
            L("Ziehen Sie den Punkt, zeigt der Viewer den neuen Wert an <span class=\"cn\">1</span>; beim Loslassen rechnet das Objekt neu.",
              "Drag the point and the viewer shows the new value <span class=\"cn\">1</span>; on release the object recalculates.")),
           P(L("Längen bewegen sich auf ihrer Richtung, Winkel auf dem Bogen. Liegen zwei Längen auf demselben Punkt, wird er zur <strong>pinken Scheibe</strong> und frei beweglich — beide Werte ändern sich gemeinsam, etwa an den Ecken einer Kontur.",
              "Lengths move along their direction, angles along the arc. If two lengths share one point it becomes a <strong>pink disc</strong> and moves freely — both values change together, for example at the corners of a contour.")))}
    {fig("viewer-fangpunkte.png", "Abb. 05.1" if de else "Fig. 05.1", L("Hotspots eingeschaltet: Die beweglichen Fangpunkte des Lüftungsrohrs erscheinen als pinke Rauten; gezogen wird im 3D-Fenster.", "Hotspots switched on: the moving hotspots of the roof vent pipe appear as pink diamonds; they are dragged in the 3D window."), '',
         pins=[(1, '61%', '41%')], items=[(1, L("Wertanzeige während des Ziehens", "Value display while dragging"))])}
    {box('info', "INFO", L("Die Regeln folgen Andrew Watson, <em>GDL Handbook</em>, 2. Auflage, Cadimage 2011, Abschnitte 15.2.3–15.2.9, und selfGDL. Winkel-Hotspots und der Bogen von Statuscode 3000 sind in Archicad gegengeprüft (Referenzlauf 5). Im 3D-Fenster lassen sich bewegliche Hotspots ebenfalls ziehen.", "The rules follow Andrew Watson, <em>GDL Handbook</em>, 2nd edition, Cadimage 2011, sections 15.2.3–15.2.9, and selfGDL. Angle hotspots and the arc of status code 3000 have been checked in Archicad (reference run 5). Moving hotspots can be dragged in the 3D window as well."))}
''', L("Weiter mit 06 Licht und Export →", "Next: 06 Lighting and export →")))

    # ---- 06 light & export
    out.append(page(lang, '06', f'''
    <h2 class="chapter">{L("Licht, Schatten und Ausgabe", "Light, shadows and output")}</h2>
    {cols(P(L("<strong>Licht</strong> im Anzeige-Stack bietet zwei Vorgaben: „Archicad (weich)“ entspricht dem 3D-Fenster, „Sonne mit Schatten“ setzt eine Sonne mit Schlagschatten auf den Boden. Richtung, Höhe und beide Lichtstärken lassen sich einstellen; die Taste L schaltet die Schatten, der Browser merkt sich die Wahl.",
              "<strong>Light</strong> in the display stack offers two presets: “Archicad (soft)” matches the 3D window, “Sun with shadows” adds a sun casting shadows onto the ground. Direction, elevation and both intensities can be set; the key L switches the shadows, the browser remembers the choice."),
            L("<strong>Spiegelungen</strong> (im selben Fenster, Vorgabe an): Glänzende Oberflächen spiegeln eine weiche Umgebung. Wie stark, entscheiden Glanz und Spiegelung des Archicad-Materials; Glas bleibt durchsichtig.",
              "<strong>Reflections</strong> (in the same pop-up, on by default): shiny surfaces mirror soft surroundings. How strongly is decided by the shine and specular values of the Archicad material; glass stays see-through.")),
           P(L("<strong>Export</strong> (blauer Knopf der Werkzeugleiste) liefert 3D und Grundriss als PNG oder PDF. Das Grundriss-PDF ist <strong>vektoriell und maßstäblich</strong>: 1:50 auf dem kleinsten passenden Blatt von A4 bis A1, sonst 1:100 bis 1:500, mit Schriftfeld.",
              "<strong>Export</strong> (blue button of the toolbar) delivers 3D and floor plan as PNG or PDF. The floor plan PDF is <strong>vector and true to scale</strong>: 1:50 on the smallest fitting sheet from A4 to A1, otherwise 1:100 to 1:500, with a title block."),
             L("Das 3D-Modell gibt es zusätzlich als Datei: glTF (.glb, .gltf) und USDZ mit Materialien und Texturen, OBJ, STL und PLY als reine Geometrie — in Metern, mit dem sichtbaren Stand.",
               "The 3D model is also available as a file: glTF (.glb, .gltf) and USDZ with materials and textures, OBJ, STL and PLY as geometry only — in metres, as currently shown.")))}
    {fig(L("viewer-spiegelungen.png", "viewer-spiegelungen-en.png"), "Abb. 06.1" if de else "Fig. 06.1", L("Lüftungsrohr mit eingeschalteten Spiegelungen, daneben das Licht-Fenster.", "Roof vent pipe with reflections switched on, next to it the light pop-up."), 'half')}
    {fig("export-grundriss-pdf.png", "Abb. 06.2" if de else "Fig. 06.2", L("Grundriss-PDF des Lüftungsrohrs, maßstäblich auf A4 quer, unten das Schriftfeld.", "Floor plan PDF of the roof vent pipe, to scale on A4 landscape, title block at the bottom."), 'half')}
''', L("Weiter mit 07 Einbetten →", "Next: 07 Embedding →")))

    # ---- 07 embedding (2 pages)
    out.append(page(lang, '07', f'''
    <h2 class="chapter">{L("Auf Webseiten einbinden", "Embedding on web pages")}</h2>
    <p class="lead">{L("Eingebunden wird per <span class=\"mono\">iframe</span>. Welches Objekt erscheint und wie, steht in der Adresse.", "Embedding uses an <span class=\"mono\">iframe</span>. Which object appears, and how, is set in the address.")}</p>
    {table(L("ADRESSE", "ADDRESS"), [L("ZUSATZ", "PARAMETER"), L("WIRKUNG", "EFFECT")], [
        ("?gsm=Name · A,B", L("Dieses Objekt (GSM-Name wie in Archicad) · nur diese Objekte zur Auswahl", "This object (GSM name as in Archicad) · only these objects to choose from")),
        ("?ordner=id,id · ?id=", L("Nur die Objekte dieser Sammlungen, auch ausgeblendeter (gleich: <span class=\"mono\">?lib=</span>) · ein Objekt über seine Kennung (Kapitel 08)", "Only the objects of these collections, hidden ones too (same: <span class=\"mono\">?lib=</span>) · one object by its id (chapter 08)")),
        ("?embed=1", L("Für andere Webseiten: nur Oberfläche, Parameter und Info, Statusleiste nur bei Fehlern; bei einem Namen keine Auswahl", "For other web pages: interface, parameters and info only, status bar only for problems; no choice with a single name")),
        ("?ui=voll|kompakt|schlicht", L("Oberfläche: alles · kompakt (Vorgabe bei embed=1) · schlicht für GDL-Referenzen: nur Ansicht, Einstellungen aufklappbar, Hinweise unten", "Interface: everything · compact (default with embed=1) · plain for GDL references: view only, settings fold out, hints below")),
        ("?panel=0|1", L("Panel eingeklappt oder offen; schmale Fenster beginnen eingeklappt", "Panel folded or open; narrow windows start folded")),
        ("?layout=stapel|normal", L("Dialog, 3D und Grundriss übereinander, einzeln schaltbar (Vorgabe in VS Code)", "Dialog, 3D and floor plan stacked, each switchable (default in VS Code)")),
        ("?start=auto|3d|2d|dialog", L("Erste Ansicht; auto = 3D, ohne Körper Grundriss, sonst Dialog", "First view; auto = 3D, without bodies floor plan, otherwise dialog")),
        ("?theme=light|dark", L("Hell oder dunkel, sonst die letzte Wahl bzw. das System; die einbettende Seite kann per Nachricht umschalten", "Light or dark, otherwise the last choice or the system; the embedding page can switch it by message")),
        ("?lang=de|en", L("Sprache, sonst die letzte Wahl bzw. die des Browsers", "Language, otherwise the last choice or the browser's")),
        ("?src=auto", L("Nur lokal: Live-Vorschau, liest die Quellen aus dem Quellordner (Kapitel 09)", "Local only: live preview, reads the sources from the source folder (chapter 09)")),
    ], mono_cols=(0,))}
    {table(L("CMS", "CMS"), [L("SCHRITT", "STEP"), L("INHALT", "CONTENT")], [
        (L("Feld", "Field"), L("Ein Feld je Objekt- oder Befehlsseite enthält den GSM-Namen", "One field per object or command page holds the GSM name")),
        (L("Vorlage", "Template"), "<span class=\"mono\">&lt;iframe src=\"https://viewer.example.com/?embed=1&amp;gsm=…\"&gt;</span>"),
        (L("Erlaubt", "Allowed"), L("Einbettung nur auf den freigegebenen Domains und deren Subdomains (CSP, Kapitel 12)", "Embedding only on the permitted domains and their subdomains (CSP, chapter 12)")),
    ])}
    {box('tip', L("TIPP", "TIP"), L("Direktlink und fertigen iframe-Code erzeugt die Verwaltung (Kapitel 08). Leere Felder zeigen nichts an — die Vorlage blendet das iframe dann aus.", "The admin page makes the direct link and ready iframe code (chapter 08). Empty fields show nothing — the template then hides the iframe."))}
''', L("07 Einbetten · Adressen", "07 Embedding · addresses")))
    out.append(page(lang, '07', f'''
    <h2 class="chapter">{L("GDL-Referenzen: Vorschau auf Befehlsseiten", "GDL references: a preview on command pages")}</h2>
    {cols(P(L("Möglich ist die Vorschau auch in GDL-Referenzen oder Kompendien wie z. B. selfGDL.de: Jede Befehlsseite mit eingetragenem GDL-Objekt zeigt unten den Abschnitt <strong>Vorschau</strong>. Der Viewer lädt, sobald man dorthin scrollt, und folgt dem Hell/Dunkel-Schalter der Seite. Er läuft dort in der schlichten Oberfläche (<span class=\"mono\">?ui=schlicht</span>): 3D, Grundriss und aufklappbare Einstellungen.",
              "The preview is also possible in GDL references or compendiums such as selfGDL.de: every command page with a GDL object shows the section <strong>Preview</strong> at the bottom. The viewer loads when you scroll there and follows the page's light/dark switch. It runs there in the plain interface (<span class=\"mono\">?ui=schlicht</span>): 3D, floor plan and fold-out settings.")),
           P(L("Im CMS steuert das Feld <strong>„Vorschau im GDL Viewer“</strong> die erste Ansicht: automatisch, 3D, Grundriss, Dialog oder aus. Bibliotheken mit öffentlichen Beispielobjekten lassen sich als offen markieren — dann zeigt der Viewer auch Meldungen mit Zeilennummern.",
              "In the CMS the field <strong>“Preview in GDL Viewer”</strong> sets the first view: automatic, 3D, floor plan, dialog or off. Libraries with public example objects can be marked open — the viewer then also shows messages with line numbers.")))}
    {fig("selfgdl-vorschau.png", "Abb. 07.1" if de else "Fig. 07.1", L("Vorschau auf der Befehlsseite zu BLOCK in einem GDL-Kompendium, schlichte Oberfläche, helles Thema.", "Preview on the command page for BLOCK in a GDL compendium, plain interface, light theme."))}
    {box('info', "INFO", L("Liegen Viewer und einbettende Seite beim selben Betreiber, werden keine Daten an Dritte übertragen.", "If the viewer and the embedding page are run by the same operator, no data is passed on to third parties."))}
''', L("Weiter mit 08 Objekte bereitstellen →", "Next: 08 Providing objects →")))

    # ---- 08 providing objects
    out.append(page(lang, '08', f'''
    <h2 class="chapter">{L("Bibliotheken aus Quellpfaden", "Libraries from source paths")}</h2>
    {cols(P(L("Jeder Eintrag unter <span class=\"mono\">sources</span> wird zur Bibliothek. Ein <strong>Projektordner</strong> wird als Ganzes gelesen: Maßgeblich ist, was im Bibliotheksordner kompiliert liegt; zu jeder GSM sucht der Viewer die Quelle im Quellordner. Gibt es keine, wandelt er die GSM mit dem LP_XMLConverter um, eine passwortgeschützte über die Library-XML.",
              "Every entry under <span class=\"mono\">sources</span> becomes a library. A <strong>project folder</strong> is read as a whole: what counts is what is compiled in the library folder; for every GSM the viewer looks for the source in the source folder. If there is none, it converts the GSM with the LP_XMLConverter, a password-protected one via the library XML."),
            L("Einen <strong>beliebigen Ordner</strong> durchsucht er nach Quellordnern, HSF, Library-XML und GSM. Gibt es ein Objekt in mehreren Formen, gilt: Quellordner vor HSF vor XML vor GSM.",
              "<strong>Any other folder</strong> is searched for source folders, HSF, library XML and GSM. If an object exists in several forms: source folder before HSF before XML before GSM.")),
           P(L("Ob ein Objekt in der Auswahl erscheint, entscheidet <span class=\"mono\">IsPlaceable</span>. <span class=\"mono\">CALL</span> findet jedes Objekt — zuerst in der eigenen Bibliothek. Türen und Fenster erkennt der Viewer am Subtyp. UI-Bilder und Textdateien gelten je Bibliothek; Objekte lesen sie mit <span class=\"mono\">OPEN … LIBRARY</span>, nie über einen Pfad.",
              "Whether an object appears in the selection is decided by <span class=\"mono\">IsPlaceable</span>. <span class=\"mono\">CALL</span> finds every object — first in its own library. Doors and windows are recognised by their subtype. UI pictures and text files belong to the library; objects read them with <span class=\"mono\">OPEN … LIBRARY</span>, never by a path."),
             L("Geprüft wird alle <span class=\"mono\">autoSync</span> Sekunden; eingelesen wird nur, was sich geändert hat. Bibliotheken ohne Eintrag bleiben unberührt, ein gelöschter Eintrag entfernt nichts.",
               "The check runs every <span class=\"mono\">autoSync</span> seconds; only what changed is read again. Libraries without an entry stay untouched, a removed entry deletes nothing.")))}
    {table(L("WERKZEUGE (server/bin)", "TOOLS (server/bin)"), [L("AUFRUF", "CALL"), L("ZWECK", "PURPOSE")], [
        ("sync-sources.php [--alle] [--lib id]", L("Quellen sofort abgleichen; <span class=\"mono\">--alle</span> liest alles neu, <span class=\"mono\">--liste</span> zeigt die Bibliotheken", "Sync the sources at once; <span class=\"mono\">--alle</span> reads everything again, <span class=\"mono\">--liste</span> shows the libraries")),
        ("import-library.php &lt;Projektordner&gt;", L("Ein Projekt einmalig ohne Eintrag; <span class=\"mono\">--pictures &lt;Ordner&gt;</span> wie <span class=\"mono\">pictures</span> in der config.json: fehlende Makrobilder aus der gleichnamigen GSM, etwa der ausgepackten Archicad-Bibliothek", "One project once, without an entry; <span class=\"mono\">--pictures &lt;folder&gt;</span> like <span class=\"mono\">pictures</span> in config.json: missing macro pictures from the GSM of the same name, e.g. the unpacked Archicad library")),
        ("command-coverage.php · library-scan.php", L("Befehlsliste neu erzeugen · alle Objekte rechnen, Fehler nach Art zählen", "Rebuild the command list · run all objects, count errors by kind")),
    ], mono_cols=(0,))}
''', L("08 Objekte bereitstellen · Quellpfade", "08 Providing objects · source paths")))
    out.append(page(lang, '08', f'''
    <h2 class="chapter">{L("Sammlungen und Verwaltung", "Collections and the admin page")}</h2>
    <p class="lead">{L("Eine <strong>Sammlung</strong> ist ein Ordner unter dem Hauptordner — auf dem Webserver <span class=\"mono\">bibliothek/</span>, in der App der gewählte Ordner. Sichtbare Sammlungen erscheinen in der Objektwahl, ausgeblendete nur über einen Link.",
                      "A <strong>collection</strong> is a folder below the main folder — <span class=\"mono\">bibliothek/</span> on the web server, the chosen folder in the app. Visible collections appear in the object choice, hidden ones only through a link.")}</p>
    {cols(P(L("Die <strong>Verwaltung</strong> (<span class=\"mono\">admin.html</span>; in der App Datei → Sammlungen verwalten, ⌘2) legt Sammlungen an, benennt sie, blendet sie ein und aus, nimmt Ordner oder ZIP-Dateien entgegen und löscht Objekte oder ganze Sammlungen. Hochladen lassen sich Quellordner, HSF und Library-XML — kein GSM, online gibt es keinen Converter.",
              "The <strong>admin page</strong> (<span class=\"mono\">admin.html</span>; in the app File → Manage collections, ⌘2) creates collections, names them, shows and hides them, takes folders or ZIP files and deletes objects or whole collections. Source folders, HSF and library XML can be uploaded — no GSM, there is no converter online."),
            L("Die Bibliotheken des Pakets (z. B. selfgdl) sind ebenfalls Sammlungen, mit denselben Kennungen — bestehende Links bleiben gültig. Sie lassen sich nur ein- und ausblenden.",
              "The libraries of the package (e.g. selfgdl) are collections too, with the same ids — existing links stay valid. They can only be shown or hidden.")),
          P(L("<strong>Zugang:</strong> online nur mit Passwort (Kapitel 12), höchstens fünf Anmeldeversuche je Minute, angemeldet bleibt man acht Stunden. Ohne Passwort ist die Verwaltung aus. Auf dem eigenen Rechner genügt <span class=\"mono\">\"admin\": {\"local\": true}</span> — nur für Aufrufe von 127.0.0.1 unter <span class=\"mono\">localhost</span> oder einem <span class=\"mono\">.test</span>-Namen.",
              "<strong>Access:</strong> online with a password only (chapter 12), at most five login attempts per minute, a login lasts eight hours. Without a password the admin page is off. On your own computer <span class=\"mono\">\"admin\": {\"local\": true}</span> is enough — only for requests from 127.0.0.1 under <span class=\"mono\">localhost</span> or a <span class=\"mono\">.test</span> name."),
            L("In der <strong>App</strong> sind die Sammlungen die Unterordner des Hauptordners. Ordner und Dateien ändert man im Finder bzw. Explorer; die Verwaltung legt dort nur Namen und Sichtbarkeit fest.",
              "In the <strong>app</strong> the collections are the subfolders of the main folder. Folders and files are changed in the Finder or Explorer; there the admin page only sets names and visibility.")))}
    {fig(L("viewer-admin.png", "viewer-admin-en.png"), "Abb. 08.1" if de else "Fig. 08.1", L("Verwaltung: neue Sammlung anlegen; je Sammlung Name, Kennung, Herkunft und Sichtbarkeit.", "Admin page: create a new collection; per collection name, id, origin and visibility."), 'half')}
''', L("08 Objekte bereitstellen · Sammlungen", "08 Providing objects · collections")))
    out.append(page(lang, '08', f'''
    <h2 class="chapter">{L("Links und iframe-Code", "Links and iframe code")}</h2>
    <p class="lead">{L("Unten auf der Verwaltungsseite: Sammlungen oder ein einzelnes Objekt wählen, die Oberfläche festlegen — Direktlink und iframe-Code stehen zum Kopieren bereit.",
                      "At the bottom of the admin page: choose collections or a single object, set the interface — direct link and iframe code are ready to copy.")}</p>
    {fig(L("viewer-links.png", "viewer-links-en.png"), "Abb. 08.2" if de else "Fig. 08.2", L("Link und Oberfläche wählen, darunter der iframe-Code und die erlaubten Seiten.", "Choosing link and interface, below it the iframe code and the permitted sites."))}
    {table(L("OBERFLÄCHE", "INTERFACE"), [L("WAHL", "CHOICE"), L("WOFÜR", "WHAT FOR")], [
        (L("Vorgabe", "Default"), L("allein aufgerufen voll, eingebettet kompakt", "full when called on its own, compact when embedded")),
        (L("voll", "full"), L("alle Werkzeuge", "all tools")),
        ("Kompakt", L("Bereiche ohne Entwicklerwerkzeuge", "areas without developer tools")),
        (L("schlicht", "plain"), L("Reiter, für Dokumentationsseiten wie selfGDL.de", "tabs, for documentation pages such as selfGDL.de")),
    ])}
    {box('info', "INFO", L("Einbetten erlaubt der Server nur auf den Seiten aus <span class=\"mono\">embed</span> in der config.json (Kapitel 12) — die Verwaltung nennt sie unter dem iframe-Code.", "The server allows embedding only on the sites in <span class=\"mono\">embed</span> in config.json (chapter 12) — the admin page lists them below the iframe code."))}
''', L("Weiter mit 09 Live-Vorschau →", "Next: 09 Live preview →")))

    # ---- 09 live preview (VS Code extension gdl-joe.gdl-viewer)
    out.append(page(lang, '09', f'''
    <h2 class="chapter">{L("Speichern und sofort sehen", "Save and see it at once")}</h2>
    <p class="lead">{L("Die Erweiterung <strong>GDL Viewer</strong> für VS Code zeigt das Objekt der aktiven GDL-Datei neben dem Editor — 3D, Grundriss und Einstellungsdialog, gerechnet direkt aus dem Quellordner, ohne Kompilieren.",
                      "The <strong>GDL Viewer</strong> extension for VS Code shows the object of the active GDL file next to the editor — 3D, floor plan and settings dialog, calculated straight from the source folder, without compiling.")}</p>
    {steps([
        (1, L("Installieren", "Install"), L("<span class=\"mono\">code --install-extension gdl-viewer-darwin-arm64-&lt;Version&gt;.vsix</span> — ein Paket je Plattform, Server und PHP inklusive.", "<span class=\"mono\">code --install-extension gdl-viewer-darwin-arm64-&lt;Version&gt;.vsix</span> — one package per platform, server and PHP included.")),
        (2, L("Vorschau öffnen", "Open the preview"), L("Auge-Symbol oben rechts im Editor einer <span class=\"mono\">.gdl</span>-Datei, „GDL-Vorschau“ in der Statusleiste oder <span class=\"mono\">⇧⌘P</span> → <strong>GDL Viewer: Vorschau öffnen</strong>. Der Server startet mit.", "Eye icon at the top right of a <span class=\"mono\">.gdl</span> editor, “GDL-Vorschau” in the status bar or <span class=\"mono\">⇧⌘P</span> → <strong>GDL Viewer: Vorschau öffnen</strong>. The server starts with it.")),
        (3, L("Skript speichern", "Save a script"), L("Jedes Speichern rechnet neu; eingestellte Werte bleiben. Die Vorschau folgt dem Editor, Makros desselben Projekts lassen das Objekt stehen.", "Every save recalculates; adjusted values stay. The preview follows the editor, macros of the same project keep the object in view.")),
        (4, L("Meldungen", "Messages"), L("Fehler als rote Wellenlinie in der Skriptzeile (auch im Makro), unbekannte Befehle gelb, <span class=\"mono\">PRINT</span> im Ausgabefenster.", "Errors as a red squiggle at the script line (macros too), unknown commands in yellow, <span class=\"mono\">PRINT</span> in the output channel.")),
        (5, L("Zur Quelle springen", "Jump to the source"), L("Ein Klick auf Körper, Grundrisslinie oder einen Eintrag unter „Hinweise“ öffnet das Skript — auch im Makro — an der erzeugenden Zeile. Im Browser nennt die Statusleiste Skript und Zeile (nur bei offenen Quellen).", "A click on a body in 3D, on a line in the floor plan (projected ones too) or on an entry under “Hints” opens the script — macros too — at the line that creates it. In the browser the status bar names script and line (open sources only).")),
    ])}
    {fig("viewer-vscode.png", "Abb. 09.1" if de else "Fig. 09.1", L("Die Vorschau in VS Code, dunkles Thema: Sie steht als Reiter neben dem Editor. Hinweise nennen ihre Anzahl, ein Klick springt zur Skriptzeile.", "The preview in VS Code, dark theme: it sits in a tab next to the editor. Hints show their number, a click jumps to the script line."), '')}
''', L("09 Live-Vorschau · Ablauf", "09 Live preview · workflow")))
    out.append(page(lang, '09', f'''
    <h2 class="chapter">{L("Einstellungen und Sicherheit", "Settings and security")}</h2>
    {table(L("EINSTELLUNGEN (BENUTZEREINSTELLUNGEN VON VS CODE)", "SETTINGS (VS CODE USER SETTINGS)"), [L("EINSTELLUNG gdlViewer.…", "SETTING gdlViewer.…"), L("WIRKUNG · VORGABE", "EFFECT · DEFAULT")], [
        (".sourceRoot", L("Freigegebene Ordner mit den GDL-Projekten, einer oder eine Liste; der Server zeigt nur Objekte darunter · liegt ein Objekt außerhalb, gibt ein Klick in der Meldung seinen Ordner frei · ohne <span class=\"mono\">02_source</span> bilden alle Objekte darunter eine Bibliothek, z. B. HSF aus libpart2hsf", "Shared folders with the GDL projects, one or a list; the server shows objects below them only · for an object outside, one click in the message shares its folder · without <span class=\"mono\">02_source</span> all objects below it form one library, e.g. HSF from libpart2hsf")),
        (".serverScript", L("Leer: der mitgelieferte Vorschau-Server · sonst ein eigenes Startskript, z. B. <span class=\"mono\">server/bin/dev-viewer.sh</span> · leer", "Empty: the bundled preview server · otherwise a start script of your own, e.g. <span class=\"mono\">server/bin/dev-viewer.sh</span> · empty")),
        (".port", L("Port des Vorschau-Servers auf 127.0.0.1 · 8090", "Port of the preview server on 127.0.0.1 · 8090")),
        (".followEditor", L("Vorschau folgt dem aktiven Editor; Makros desselben Projekts lassen das Objekt stehen · an", "Preview follows the active editor; macros of the same project keep the object · on")),
        (".autoOpen", L("Vorschau öffnet sich selbst, sobald ein Skript aus einem Quellordner aktiv wird · aus", "Preview opens by itself as soon as a script from a source folder becomes active · off")),
    ], mono_cols=(0,))}
    {cols(P(L("<strong>Anordnung:</strong> In VS Code liegen Dialog, 3D und Grundriss übereinander. Die Schalter <strong>Dialog · 3D · Grundriss</strong> in der Werkzeugleiste (Tasten 0 · 1 · 2) blenden jeden Bereich ein und aus — alle drei, zwei oder einer; einer bleibt immer. Die Wahl merkt sich die Vorschau.",
           "<strong>Layout:</strong> in VS Code the dialog, 3D and floor plan are stacked. The switches <strong>Dialog · 3D · Grundriss</strong> in the toolbar (keys 0 · 1 · 2) show and hide each part — all three, two or one; one always stays. The preview remembers the choice.")) + box('info', "INFO", L("Nur lokal: Der Server antwortet nur auf 127.0.0.1 und zeigt nur Objekte unter dem Projektordner. Startskript und Projektordner gelten nur aus den Benutzereinstellungen — ein geöffneter Arbeitsbereich kann kein Startskript vorgeben.", "Local only: the server answers on 127.0.0.1 only and shows objects below the project folder only. Start script and project folder are taken from the user settings only — an opened workspace cannot set a start script.")), fig("viewer_vs_code_neu.png", "Abb. 09.2" if de else "Fig. 09.2", L("VS-Code-Vorschau, helles Thema: Dialog und 3D übereinander.", "VS Code preview, light theme: dialog and 3D stacked."), ''))}
''', L("Weiter mit 10 Ordner öffnen →", "Next: 10 Opening a folder →")))

    # ---- 10 open folder
    out.append(page(lang, '10', f'''
    <h2 class="chapter">{L("Eigene Objekte ohne Installation", "Your own objects, nothing to install")}</h2>
    {cols(P(L("<strong>Öffnen</strong> neben der Objektwahl nimmt einen Ordner mit GDL-Quellen entgegen — ein Objekt oder eine ganze Bibliothek mit Makros. Der Browser schickt nur Skripte, Parameterlisten und Bilder an den Server.",
              "<strong>Open</strong> next to the object choice takes a folder with GDL sources — one object or a whole library with macros. The browser only sends scripts, parameter lists and pictures to the server."),
            L("Die Dateien liegen dort unter einem Zufallskennzeichen und werden nach <strong>einer Stunde</strong> gelöscht.", "The files are kept there under a random token and deleted after <strong>one hour</strong>.")),
           P(L("Weil es eigener Code ist, zeigt der Viewer alle Meldungen mit Zeilennummer. Kompilierte <span class=\"mono\">.gsm</span> vorher mit dem LP_XMLConverter in HSF umwandeln (<span class=\"mono\">libpart2hsf</span>).",
              "As it is your own code, the viewer shows all messages with line numbers. Convert compiled <span class=\"mono\">.gsm</span> to HSF with the LP_XMLConverter first (<span class=\"mono\">libpart2hsf</span>)."),
             L("In der <strong>App</strong> wählt derselbe Knopf den Hauptordner (Kapitel 03); dort liest sie auch GSM und LCF, wenn Archicad installiert ist.",
               "In the <strong>app</strong> the same button chooses the main folder (chapter 03); there it also reads GSM and LCF if Archicad is installed.")))}
    {table(L("FORMATE", "FORMATS"), [L("FORMAT", "FORMAT"), L("ERKANNT AN", "RECOGNISED BY")], [
        (L("Quellordner", "Source folder"), "1-Master-Script.gdl … 8-Backward-Script.gdl,<br>Parameters.xml"),
        ("HSF", "scripts/1d.gdl, 2d.gdl, 3d.gdl, ui.gdl, vl.gdl …,<br>paramlist.xml, libpartdata.xml"),
    ], mono_cols=(1,))}
    {kv([(L("Größe je Upload", "Size per upload"), "10 MB · 600 " + L("Dateien", "files")), (L("Uploads je Minute", "Uploads per minute"), "10"), (L("Aufbewahrung", "Kept for"), L("1 Stunde", "1 hour"))])}
    {box('warn', L("WARNUNG", "WARNING"), L("Auf dem Webserver ist der Upload <strong>ausgeschaltet</strong>. Einschalten erst mit einem Satz in der Datenschutzerklärung — Paket mit <span class=\"mono\">--mit-upload</span> bauen.", "On the web server the upload is <strong>switched off</strong>. Switch it on only with a sentence in the privacy policy — build the package with <span class=\"mono\">--mit-upload</span>."))}
''', L("Weiter mit 11 Grenzen und Meldungen →", "Next: 11 Limits and messages →")))

    # ---- 11 limits
    out.append(page(lang, '11', f'''
    <h2 class="chapter">{L("Was der Viewer (noch) nicht kann", "What the viewer cannot do (yet)")}</h2>
    {cols(P(L(f"Von den {COUNTS[0]} Befehlen des Kompendiums selfGDL.de führt der Viewer {COUNTS[1]} aus: {COUNTS[2]} vollständig, {COUNTS[3]} eingeschränkt, {COUNTS[4]} ohne sichtbare Wirkung. Die vollständige Liste steht in Kapitel 16.",
              f"Of the {COUNTS[0]} commands of the compendium selfGDL.de the viewer runs {COUNTS[1]}: {COUNTS[2]} fully, {COUNTS[3]} restricted, {COUNTS[4]} without a visible effect. The complete list is in chapter 16."),
            L("Die gezeichnete 2D-Symbolik (<span class=\"mono\">FRAGMENT2</span>) übernimmt der Import aus Library-XML und HSF. Es fehlen vor allem NURBS-Körper, <span class=\"mono\">RULEDSHELL</span> und Dach- und Wandkörper (<span class=\"mono\">CROOF_</span>, <span class=\"mono\">XWALL_</span>, <span class=\"mono\">POLYROOF</span> …).",
              "The import takes over the drawn 2D symbol (<span class=\"mono\">FRAGMENT2</span>) from library XML and HSF. Missing are mainly NURBS bodies, <span class=\"mono\">RULEDSHELL</span> and roof and wall bodies (<span class=\"mono\">CROOF_</span>, <span class=\"mono\">XWALL_</span>, <span class=\"mono\">POLYROOF</span> …).")),
           bullets([L("Unbekannte Befehle meldet die Statuszeile als „Befehl unbekannt, bitte nachpflegen“, mit Skript und Zeile im Bereich „Hinweise“.", "The status line reports unknown commands as “unknown command”, with script and line in the “Hints” area."),
                    L("Eigenschaften- und Migrationsskripte führt der Viewer nicht aus.", "The viewer does not run property and migration scripts."),
                    L("Makros der eingebauten Archicad-Bibliothek (<span class=\"mono\">BuiltInLibraryParts</span>) lassen sich nicht auspacken; ihre Aufrufe überspringt der Viewer mit einer Warnung.", "Macros of Archicad's built-in library (<span class=\"mono\">BuiltInLibraryParts</span>) cannot be unpacked; the viewer skips their calls with a warning."),
                    L("Meldungen auf Deutsch oder Englisch; <span class=\"mono\">PRINT</span> und Texte der Objekte bleiben unübersetzt.", "Messages in German or English; <span class=\"mono\">PRINT</span> and texts of the objects stay untranslated."),
                    L("Texturen: Die der Archicad-27-Standardattribute liefert der Viewer mit; Bilder für eine eigene Attributtabelle holt <span class=\"mono\">bin/import-textures.php</span>.", "Textures: the viewer comes with those of the Archicad 27 standard attributes; pictures for a table of your own are fetched by <span class=\"mono\">bin/import-textures.php</span>.")]))}
    {fig("viewer-hinweise.png", "Abb. 11.1" if de else "Fig. 11.1", L("Bereich „Hinweise“ in der Live-Vorschau (Innentür mit Holzzarge).", "“Hints” area in the live preview (interior door with wooden frame)."), 'half')}
''', L("Weiter mit 12 Auslieferung →", "Next: 12 Deployment →")))

    # ---- 12 deployment
    out.append(page(lang, '12', f'''
    <h2 class="chapter">{L("Paket bauen, sicher ausliefern", "Build the package, deploy safely")}</h2>
    {steps([
        (1, L("Paket bauen", "Build the package"), L("<span class=\"mono\">deploy-config/build-viewer.sh</span> — optional <span class=\"mono\">--mit-upload</span>. Es enthält die Texturen, die eingelesenen Bibliotheken und eine config.json ohne Quellen; das Passwort der Verwaltung übernimmt es aus <span class=\"mono\">live</span> (<span class=\"mono\">php bin/admin-password.php</span>), sonst bleibt sie aus.", "<span class=\"mono\">deploy-config/build-viewer.sh</span> — optionally <span class=\"mono\">--mit-upload</span>. It holds the textures, the libraries already read and a config.json without sources; it takes the admin password from <span class=\"mono\">live</span> (<span class=\"mono\">php bin/admin-password.php</span>), otherwise the admin page stays off.")),
        (2, L("Live-Stand sichern", "Back up the live state"), L("Ordner auf dem Server herunterladen und mit dem letzten Paket vergleichen.", "Download the folder from the server and compare it with the last package.")),
        (3, L("Paket hochladen", "Upload the package"), L("Überschreiben, <span class=\"mono\">public/index.html</span> zuletzt, alte Assets löschen. <span class=\"mono\">bibliothek/</span> auf dem Server nie löschen — dort liegen die Sammlungen der Verwaltung. Dokumentenstamm ist <span class=\"mono\">public/</span>; im Stammordner keine <span class=\"mono\">.htaccess</span>.", "Overwrite, <span class=\"mono\">public/index.html</span> last, delete old assets. Never delete <span class=\"mono\">bibliothek/</span> on the server — it holds the collections of the admin page. The document root is <span class=\"mono\">public/</span>; no <span class=\"mono\">.htaccess</span> in the package root.")),
        (4, L("Live prüfen", "Check live"), L("Sperren und Header abrufen, alle Objekte rechnen; Oberflächentest gegen live: <span class=\"mono\">GDLWEB_URL=https://viewer.example.com npm run test:ui</span>.", "Call locks and headers, run all objects; interface test against live: <span class=\"mono\">GDLWEB_URL=https://viewer.example.com npm run test:ui</span>.")),
    ])}
    {table(L("SCHUTZ", "PROTECTION"), [L("MASSNAHME", "MEASURE"), L("WIRKUNG", "EFFECT")], [
        (L("Webroot public/", "Web root public/"), L("Quellen, Programm und Speicher außerhalb, zusätzlich gesperrt", "Sources, code and storage outside, additionally locked")),
        ("CSP frame-ancestors", L("Einbettung nur auf den Seiten aus <span class=\"mono\">embed</span> in der config.json; das Paket-Skript setzt sie in die .htaccess", "Embedding only on the sites in <span class=\"mono\">embed</span> in config.json; the package script writes them into the .htaccess")),
        (L("Zugriffsbegrenzung", "Rate limit"), L("120 Berechnungen je Minute und Besucher, Adressen nur gehasht", "120 calculations per minute and visitor, addresses hashed only")),
        (L("Meldungen", "Messages"), L("Zeilennummern nur bei offenen Quellen, nie bei geschlossenen Objekten", "Line numbers only for open sources, never for closed objects")),
        (L("Verwaltung", "Admin page"), L("Nur der Passwort-Hash in der config.json; Cookie HttpOnly und SameSite=Strict, Kopfzeile X-GDL-Admin; fünf Versuche je Minute", "Only the password hash in config.json; cookie HttpOnly and SameSite=Strict, header X-GDL-Admin; five attempts per minute")),
        ("Text-Add-on", L("Nichts wird auf die Festplatte geschrieben: Dateien nur auf Klick als Download, immer als Text (.txt, .csv …) — nie als Skript oder Programm", "Nothing is written to disk: files only as a download on click, always as text (.txt, .csv …) — never as a script or program")),
    ])}
    {box('warn', L("WARNUNG", "WARNING"), L("Deployment-Regel: Eine lokale Datei ist nie automatisch identisch mit der Live-Fassung. Vor jedem Überschreiben Live-Fassung sichern und vergleichen.", "Deployment rule: a local file is never automatically identical to the live version. Back up and compare the live version before overwriting anything."))}
''', L("12 Auslieferung · Webserver", "12 Deployment · web server")))
    out.append(page(lang, '12', f'''
    <h2 class="chapter">{L("App und Erweiterung bauen", "Building the app and the extension")}</h2>
    {table(L("AUFRUFE", "CALLS"), [L("AUFRUF", "CALL"), L("ERGEBNIS", "RESULT")], [
        ("desktop/build.sh mac --signiert", L("DMG für Apple Silicon und Intel, signiert (Developer ID) und notarisiert; im eigenen Terminal (Schlüsselbund), das Notarisieren dauert mitunter Minuten", "DMG for Apple Silicon and Intel, signed (Developer ID) and notarized; in your own terminal (keychain), notarizing may take minutes")),
        ("desktop/build.sh mac", L("dasselbe unsigniert, für eigene Tests", "the same unsigned, for your own tests")),
        ("desktop/build.sh win", L("Setup für Windows x64, auf dem Mac gebaut, unsigniert", "Setup for Windows x64, built on the Mac, unsigned")),
        ("vscode-extension/build-standalone.sh", L("drei VSIX: <span class=\"mono\">darwin-arm64</span>, <span class=\"mono\">darwin-x64</span>, <span class=\"mono\">win32-x64</span>", "three VSIX: <span class=\"mono\">darwin-arm64</span>, <span class=\"mono\">darwin-x64</span>, <span class=\"mono\">win32-x64</span>")),
    ], mono_cols=(0,))}
    {cols(P(L("Beide Pakete enthalten den Server-Code, die Archicad-27-Attribute mit Texturen (Erlaubnis von Graphisoft), die neutrale Tabelle als Rückfall und die gebaute Oberfläche — keine Bibliotheken, keine config.json. Dazu kommt ein statisches PHP 8.4 aus static-php-cli (MIT), einmal geladen von <span class=\"mono\">deploy-config/fetch-php.sh</span>; seine Lizenz liegt bei.",
              "Both packages hold the server code, the Archicad 27 attributes with textures (Graphisoft's permission), the neutral table as a fallback and the built interface — no libraries, no config.json. Added to it is a static PHP 8.4 from static-php-cli (MIT), downloaded once by <span class=\"mono\">deploy-config/fetch-php.sh</span>; its licence is included.")),
          P(L("Die Versionsnummer steht an vier Stellen gleich: <span class=\"mono\">client/package.json</span>, <span class=\"mono\">desktop/package.json</span>, <span class=\"mono\">vscode-extension/package.json</span> und <span class=\"mono\">server/src/Version.php</span>. Die App zeigt sie unter „Über GDL Viewer“, der Server unter <span class=\"mono\">api.php?action=health</span>.",
              "The version number is the same in four places: <span class=\"mono\">client/package.json</span>, <span class=\"mono\">desktop/package.json</span>, <span class=\"mono\">vscode-extension/package.json</span> and <span class=\"mono\">server/src/Version.php</span>. The app shows it under “About GDL Viewer”, the server under <span class=\"mono\">api.php?action=health</span>.")))}
    {box('warn', L("WARNUNG", "WARNING"), L("Windows: Ohne Code-Signing-Zertifikat kann SmartScreen beim ersten Start warnen; Firmen mit AppLocker sperren unsignierte Programme oft ganz. Für die Weitergabe an Firmen ein Zertifikat beschaffen. Installation und Betrieb unter Windows sind geprüft (19.10.2026).",
                                                     "Windows: without a code signing certificate SmartScreen may warn on first start; companies using AppLocker often block unsigned programs entirely. Get a certificate before passing it on to companies. Installation and use on Windows have been tested (19.10.2026)."))}
''', L("Weiter mit 13 Kurzreferenz →", "Next: 13 Quick reference →")))

    # ---- 13 quick reference
    out.append(page(lang, '13', f'''
    <h2 class="chapter">{L("Der Viewer auf einen Blick", "The viewer at a glance")}</h2>
    {cols(f'<div class="tblhead">{L("ADRESSE", "ADDRESS")}</div>' + kv([("?gsm= · ?id=", L("Objekt", "object")), ("?ordner=", L("Sammlungen", "collections")), ("?embed=1", L("eingebettet", "embedded")), ("?start=", "auto · 3d · 2d · dialog"), ("?theme= · ?lang=", "light · dark · en"), ("?src=", L("Live-Vorschau", "live preview"))]),
          f'<div class="tblhead">{L("MAUS", "MOUSE")}</div>' + kv([(L("Linke Taste", "Left button"), L("drehen", "rotate")), (L("Rad", "Wheel"), "zoom"), (L("Rechte Taste", "Right button"), L("verschieben", "pan")), (L("Pinker Hotspot", "Pink hotspot"), L("Wert ziehen", "drag value")), (L("Klick auf Teil", "Click on a part"), L("Skriptzeile (VS Code)", "script line (VS Code)"))]))}
    {cols(f'<div class="tblhead">{L("TASTATUR", "KEYBOARD")}</div>' + kv([("0 · 1 · 2", L("Dialog (Stapel) · 3D · Grundriss", "dialog (stacked) · 3D · floor plan")), ("F", L("einpassen", "fit")), ("W · H · M", L("Wand · Hotspots · Bemaßung", "wall · hotspots · dimensions")), ("L", L("Schatten", "shadows"))]),
          f'<div class="tblhead">&nbsp;</div>' + kv([("/", L("Parameter suchen", "search parameters")), (L("Strg Z · Strg ⇧ Z", "Ctrl Z · Ctrl ⇧ Z"), L("rückgängig · wiederholen", "undo · redo")), ("T · ?", L("hell/dunkel · Kürzel", "light/dark · shortcuts")), ("⌘O · ⌘1 · ⌘2", L("App: Ordner · Viewer · Verwaltung", "app: folder · viewer · admin"))]))}
    {table(L("BEFEHLE IM TERMINAL", "TERMINAL COMMANDS"), [L("BEFEHL", "COMMAND"), L("ZWECK", "PURPOSE")], [
        ("herd link gdl-viewer · npm run build", L("Lokal einrichten: http://gdl-viewer.test", "Set up locally: http://gdl-viewer.test")),
        ("php bin/sync-sources.php", L("Quellen aus der config.json abgleichen", "Sync the sources of config.json")),
        ("php bin/admin-password.php", L("Passwort der Verwaltung als Hash für die config.json", "Admin password as a hash for config.json")),
        ("deploy-config/build-viewer.sh · npm run test:ui", L("Paket für den Webserver · Oberflächentest", "Package for the web server · interface test")),
        ("desktop/build.sh · build-standalone.sh", L("App · VS-Code-Pakete bauen (Kapitel 12)", "Build the app · the VS Code packages (chapter 12)")),
    ], mono_cols=(0,))}
''', L("Kurzreferenz · zum Ausdrucken", "Quick reference · for printing")))

    # ---- 14 glossary
    out.append(page(lang, '14', f'''
    <h2 class="chapter">{L("Begriffe", "Terms")}</h2>
    {table(L("BEGRIFFE", "TERMS"), [L("BEGRIFF", "TERM"), L("BEDEUTUNG", "MEANING")], [
        ("AGPL-3.0", L("GNU Affero General Public License 3.0, die Lizenz des Viewers (Kapitel 15)", "GNU Affero General Public License 3.0, the viewer's licence (chapter 15)")),
        ("API", L("Schnittstelle des Servers (<span class=\"mono\">api.php</span>); liefert nur Ergebnisse, nie Quelltext", "The server's interface (<span class=\"mono\">api.php</span>); returns results only, never source code")),
        (L("Bibliothek", "Library"), L("Alle Objekte eines GDL-Projekts oder Quellordners, Makros eingeschlossen", "All objects of a GDL project or source folder, macros included")),
        ("config.json", L("Einstellungsdatei des Viewers: Quellpfade, Hauptordner, Verwaltung, Einbetten (Kapitel 03)", "Settings file of the viewer: source paths, main folder, admin page, embedding (chapter 03)")),
        ("CSG", L("Boolesche Körperoperation (Schnitte, Gruppen) — im Browser berechnet", "Boolean solid operation (cuts, groups) — calculated in the browser")),
        ("CSP", L("Sicherheitsregel des Browsers; legt fest, wer den Viewer einbetten darf", "Browser security policy; defines who may embed the viewer")),
        (L("Hauptordner", "Main folder"), L("Ordner, dessen Unterordner die Sammlungen sind: <span class=\"mono\">bibliothek/</span> auf dem Server, in der App frei gewählt", "Folder whose subfolders are the collections: <span class=\"mono\">bibliothek/</span> on the server, freely chosen in the app")),
        ("HSF", L("Hierarchisches Quellformat von Graphisoft (scripts/, paramlist.xml)", "Graphisoft's hierarchical source format (scripts/, paramlist.xml)")),
        ("LP_XMLConverter", L("Graphisoft-Werkzeug zum Umwandeln von GSM, XML und HSF; Teil von Archicad, auch kostenlos unter <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>", "Graphisoft tool converting GSM, XML and HSF; part of Archicad, also free of charge at <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a>")),
        ("LCF", L("Bibliothekscontainer von Archicad; die App packt ihn mit dem LP_XMLConverter aus", "Archicad's library container; the app unpacks it with the LP_XMLConverter")),
        (L("Live-Vorschau", "Live preview"), L("Lokaler Modus, der Quellen direkt aus dem Quellordner liest", "Local mode reading sources straight from the source folder")),
        (L("Offene Quellen", "Open sources"), L("Bibliothek mit öffentlichen Skripten (z. B. Beispielobjekte einer GDL-Referenz) oder eigener Upload", "Library with public scripts (e.g. example objects of a GDL reference) or your own upload")),
        (L("Platzierbar", "Placeable"), L("<span class=\"mono\">IsPlaceable</span>; nur solche Objekte erscheinen in der Auswahl", "<span class=\"mono\">IsPlaceable</span>; only such objects appear in the selection")),
        (L("Sammlung", "Collection"), L("Ein Ordner unter dem Hauptordner, im Viewer eine Gruppe der Objektwahl; sichtbar oder ausgeblendet", "A folder below the main folder, a group of the object choice in the viewer; visible or hidden")),
        (L("Verwaltung", "Admin page"), L("<span class=\"mono\">admin.html</span>: Sammlungen, Hochladen, Sichtbarkeit, Links und iframe-Code (Kapitel 08)", "<span class=\"mono\">admin.html</span>: collections, upload, visibility, links and iframe code (chapter 08)")),
        (L("VS-Code-Erweiterung", "VS Code extension"), L("Zusatzmodul für VS Code; hier <span class=\"mono\">gdl-joe.gdl-viewer</span> mit der Live-Vorschau (Kapitel 09)", "Add-on module for VS Code; here <span class=\"mono\">gdl-joe.gdl-viewer</span> with the live preview (chapter 09)")),
        ("Webview", L("Ansicht innerhalb von VS Code, in der die Erweiterung den Viewer zeigt", "View inside VS Code in which the extension shows the viewer")),
    (L("Text-Add-on", "Text add-on"), L("GDL-Erweiterung von Archicad zum Lesen und Schreiben von Textdateien (<span class=\"mono\">OPEN</span>, <span class=\"mono\">INPUT</span>, <span class=\"mono\">OUTPUT</span>, <span class=\"mono\">CLOSE</span>); der Viewer bietet geschriebene Dateien zum Herunterladen an", "Archicad's GDL extension for reading and writing text files (<span class=\"mono\">OPEN</span>, <span class=\"mono\">INPUT</span>, <span class=\"mono\">OUTPUT</span>, <span class=\"mono\">CLOSE</span>); the viewer offers written files for download")),
    ])}
''', L("14 Glossar", "14 Glossary")))

    # ---- 15 closing texts (standard order)
    out.append(page(lang, '15', f'''
    <h2 class="chapter">{L("Lieferumfang, Lizenz, Kontakt", "Scope, licence, contact")}</h2>
    <div class="section"><div class="section__label">{L("LIEFERUMFANG UND INSTALLATION", "SCOPE OF DELIVERY AND INSTALLATION")}</div>
      <div class="flow">{P(L("Der Viewer ist keine LCF-Datei, sondern erscheint in drei Ausführungen (Kapitel 01): als <strong>Web-Anwendung</strong> zentral unter einer eigenen Domain — Webseiten binden ihn nur ein (Kapitel 12) —, als <strong>Desktop-App GDL Viewer</strong> für macOS und Windows und als <strong>VS-Code-Erweiterung</strong> (VSIX je Plattform).",
                             "The viewer is not an LCF file but comes in three editions (chapter 01): as a <strong>web application</strong> running centrally on a domain of its own — web pages only embed it (chapter 12) —, as the <strong>desktop app GDL Viewer</strong> (DMG for macOS, setup for Windows) and as a <strong>VS Code extension</strong> (VSIX per platform)."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("SYSTEM-VORAUSSETZUNGEN", "SYSTEM REQUIREMENTS")}</div>
      <div class="flow">{P(L("Webserver: PHP 8.3 bis 8.5, Apache mit .htaccess, z. B. all-inkl. App: macOS ab 13 (Apple Silicon, Intel), Windows 10/11 (64 Bit), PHP eingebaut; Archicad oder LP_XMLConverter nur für GSM, LCF und .libpack. Erweiterung: VS Code ab 1.85. Besucher: aktueller Browser mit WebGL; geprüft unter Windows und macOS, Tablets und Linux bisher nicht.",
                             "Web server: PHP 8.3 to 8.5 (tested with 8.4 and 8.5), Apache with .htaccess, e.g. all-inkl. App: macOS 13 or later (Apple Silicon, Intel), Windows 10/11 (64-bit); PHP is built in, Archicad or the LP_XMLConverter is only needed for GSM, LCF and .libpack. Extension: VS Code 1.85 or later. Visitors: current browser with WebGL; tested on Windows and macOS, not yet on tablets or Linux."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("SPRACHVERSIONEN UND UPDATES", "LANGUAGE VERSIONS AND UPDATES")}</div>
      <div class="flow">{P(L("Oberfläche, Meldungen und Handbuch: Deutsch und Englisch, weitere Sprachen auf Anfrage. Updates: Der Web-Viewer wird zentral aktualisiert, App und Erweiterung durch die neue Fassung; die Version meldet <span class=\"mono\">api.php?action=health</span>.",
                             "Interface and messages are available in German and English; this manual exists in a German and an English version, further language versions on request. There is no update button: the web viewer is updated centrally, app and extension by installing the new version; <span class=\"mono\">api.php?action=health</span> reports the version."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("AUSSCHLÜSSE UND LIZENZ", "DISCLAIMER AND LICENCE")}</div>
      <div class="flow">{P(L("Das Programm ist ein privates Open-Source-Projekt und wird ohne Gewähr bereitgestellt; es gelten die Abschnitte 15 und 16 der Lizenz.",
                             "The program is a private open source project and is provided without warranty; sections 15 and 16 of the licence apply."),
                           L("GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE. „Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product.“ Einzelheiten: NOTICE.md.",
                             "GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE. Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE. \"Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product.\" Details: NOTICE.md."),
                           L("Der Viewer ist Open Source unter der <strong>GNU Affero General Public License 3.0</strong> (AGPL-3.0-only): Nutzen, Ändern und Weitergeben sind erlaubt. Wer eine veränderte Fassung weitergibt oder im Netz betreibt, legt deren Quelltext unter derselben Lizenz offen. Name und Symbol gehören nicht zur Lizenz; Fremdbestandteile und die Attributtabelle von Graphisoft (Kapitel 03) nennt <span class=\"mono\">NOTICE.md</span>.",
                             "The viewer is open source under the <strong>GNU Affero General Public License 3.0</strong> (AGPL-3.0-only): using, changing and passing it on are permitted. Whoever passes on or runs a changed version on the network makes its source code available under the same licence. Name and icon are not covered by the licence; third-party parts and Graphisoft's attribute table (chapter 03) are listed in <span class=\"mono\">NOTICE.md</span>."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("FRAGEN UND ANREGUNGEN", "QUESTIONS AND SUGGESTIONS")}</div>
      <div class="flow">{P(L("Fragen, Ideen und Verbesserungswünsche sind jederzeit willkommen. Wie nutzen Sie den Viewer, was fehlt Ihnen, was könnte einfacher sein? Schreiben Sie einfach an <strong>viewer@suehlo.de</strong>.",
                             "Questions, ideas and suggestions are always welcome. How do you use the viewer, what is missing, what could be simpler? Just write to <strong>viewer@suehlo.de</strong>."))}</div></div>
''', L("15 Lieferumfang, Lizenz, Kontakt", "15 Scope, licence, contact")))

    # ---- 16 appendix: supported commands (befehle_anhang.py)
    out.extend(appendix)

    # ---- 17 history
    items_059 = [
        ('', 'NEU · 09', 'NEW · 09', "VS Code: Vorschau auch ohne 02_source — alle Objekte unter dem freigegebenen Ordner bilden eine Bibliothek, z. B. HSF aus libpart2hsf.", "VS Code: preview without 02_source too — all objects below the shared folder form one library, e.g. HSF from libpart2hsf."),
        ('', 'GEÄND · 08', 'CHG · 08', "Der Skriptordner eines HSF-Objekts darf auch Scripte oder Skripte heißen (App, VS Code, Ordner öffnen).", "The scripts folder of an HSF object may also be called Scripte or Skripte (app, VS Code, opening a folder)."),
        ('', 'FIX · 04', 'FIX · 04', "Bildkataloge im Dialog ohne Abstand zwischen den Zellen, wie in Archicad.", "Picture catalogues in the dialog without gaps between the cells, as in Archicad."),
    ]
    items_058 = [
        ('', 'NEU · 03', 'NEW · 03', "App: einen Ordner auf das Fenster ziehen — nach einer Rückfrage wird er zum Hauptordner.", "App: drag a folder onto the window — after a question it becomes the main folder."),
        ('', 'FIX · 16', 'FIX · 16', "TUBE mit rundem Querschnitt aus Statuscodes (Mittelpunkt 900, Vollkreis 4000) fehlte ohne Meldung — Türdrücker, Handlaufhalter, Stangen.", "TUBE with a round cross-section from status codes (centre 900, full circle 4000) was missing without a message — door handles, handrail brackets, rods."),
        ('', 'FIX · 16', 'FIX · 16', "REVOLVE mit Teilwinkel dreht wie Archicad von +y nach +z; ein vom Skript geschlossenes Profil bleibt geschlossen (Waschbecken).", "REVOLVE with a partial angle turns from +y towards +z as in Archicad; a profile closed by the script stays closed (wash basins)."),
        ('', 'FIX · 04', 'FIX · 04', "Knöpfe UI_NEXT und UI_PREV im Dialog blättern die Seiten wie ◀ ▶.", "UI_NEXT and UI_PREV buttons in the dialog turn the pages like ◀ ▶."),
    ]
    items_056 = [
        ('', 'NEU · 03', 'NEW · 03', "Bibliothekspakete (.libpack) von Archicad 28–30 in der App: Abhängigkeiten aus der package.info, Objektnamen, Dialogtexte und Parameter übersetzt.", "Library packages (.libpack) of Archicad 28–30 in the app: dependencies from package.info, object names, dialog texts and parameters translated."),
        ('', 'NEU · 11', 'NEW · 11', "Wie in den Graphisoft-Makros: lokalisierte Texte _(…), Arrays in Dictionaries und Dictionary-Parametern, Bruchzoll (1/2\", 8 1/2\", 0'-3 5/32\").", "As in Graphisoft's macros: localized strings _(…), arrays in dictionaries and dictionary parameters, fractional inches (1/2\", 8 1/2\", 0'-3 5/32\")."),
        ('', 'GEÄND · 03', 'CHG · 03', "Container und Pakete in einem Lauf des Konverters nach HSF (93 Stühle: 1,5 s statt rund 2 Minuten); die Titelleiste nennt die Sammlung, die gerade eingelesen wird.", "Containers and packages to HSF in one run of the converter (93 chairs: 1.5 s instead of about 2 minutes); the title bar names the collection being read."),
        ('', 'FIX · 03', 'FIX · 03', "Konverter von Archicad 30 wird gefunden (neuer Ort im Programm); eigener Konverterpfad bleibt erhalten; Attributtabelle: Herkunft und Erzeugen.", "The converter of Archicad 30 is found (new place inside the program); a converter path of your own is kept; attribute table: origin and how to create it."),
    ]
    items_055 = [
        ('', 'NEU · 01', 'NEW · 01', "Drei Ausführungen — Web-Viewer, Desktop-App GDL Viewer, VS-Code-Erweiterung — und für wen welche gedacht ist.", "Three editions — web viewer, desktop app GDL Viewer, VS Code extension — and whom each one is meant for."),
        ('', 'NEU · 03', 'NEW · 03', "Desktop-App für macOS und Windows: Hauptordner, Sammlungen, LCF und GSM über das installierte Archicad, Texturen aus dessen Oberflächenkatalog.", "Desktop app for macOS and Windows: main folder, collections, LCF and GSM via the installed Archicad, textures from its surface catalogue."),
        ('', 'NEU · 08', 'NEW · 08', "Sammlungen und Verwaltungsseite: anlegen, hochladen, ein- und ausblenden, Direktlink und iframe-Code.", "Collections and admin page: create, upload, show and hide, direct link and iframe code."),
        ('', 'GEÄND · 09', 'CHG · 09', "VS-Code-Erweiterung eigenständig: Server und PHP im Paket, kein Herd nötig.", "VS Code extension self-contained: server and PHP in the package, no Herd needed."),
        ('', 'NEU · 06', 'NEW · 06', "Spiegelungen für Glas, Wasser, Metall und Lack.", "Reflections for glass, water, metal and lacquer."),
        ('', 'NEU · 04', 'NEW · 04', "Oberfläche und Meldungen auf Deutsch und Englisch; Beschriftung „Objekt wählen“, Knopf Öffnen in der App.", "Interface and messages in German and English; label “Choose object”, Open button in the app."),
        ('', 'GEÄND · 15', 'CHG · 15', "Open Source unter AGPL-3.0.", "Open source under AGPL-3.0."),
        ('', 'FIX · 08', 'FIX · 08', "Verwaltung ohne Passwort nur bei lokalem Host-Namen — Schutz vor DNS-Rebinding.", "Admin page without password only for a local host name — protection against DNS rebinding."),
    ]
    items_040 = [
        ('', 'NEU · 03', 'NEW · 03', "Kapitel Installation: offline auf dem eigenen Rechner, Datei config.json.", "Chapter Installation: offline on your own computer, the file config.json."),
        ('', 'NEU · 08', 'NEW · 08', "Quellpfade statt Import von Hand: Projektordner, Quellordner, HSF, Library-XML und GSM werden erkannt, Änderungen von selbst eingelesen.", "Source paths instead of importing by hand: project folders, source folders, HSF, library XML and GSM are recognised, changes are read on their own."),
        ('', 'NEU · 04', 'NEW · 04', "Objektauswahl als Baum mit Ordnern und Vorschaubildern.", "Object choice as a tree with folders and preview pictures."),
        ('', 'GEÄND · 12', 'CHG · 12', "Paketname und Einbett-Domains aus der config.json; fertig gebautes Offline-Paket.", "Package name and embedding domains from config.json; ready-built offline package."),
        ('', 'NEU · 11', 'NEW · 11', "FRAGMENT2 und gezeichnete 2D-Symbolik; Vorschaubilder für Objekte ohne eigenes; Handbuch-Knopf im Viewer.", "FRAGMENT2 and the drawn 2D symbol; preview pictures for objects without one; manual button in the viewer."),
    ]
    items_030 = [
        ('', 'NEU · 04', 'NEW · 04', "Navigation über dem Dialog wie in Archicad: ◀ ▶, übergeordnete Seite, Seitenliste; Seiten, die das Objekt nur für die gezeigte Seite baut, erscheinen jetzt.", "Navigation above the dialog as in Archicad: ◀ ▶, parent page, page list; pages the object builds only for the page shown now appear."),
        ('', 'GEÄND · 04', 'CHG · 04', "Schriften, Zeilenumbruch und Dialoggröße wie in Archicad gemessen (klein 11 px, extra klein 9 px, groß 11 px, fett).", "Fonts, line breaks and dialog size as measured in Archicad (small 11 px, extra small 9 px, large 11 px, bold)."),
        ('', 'GEÄND · 05', 'CHG · 05', "Fangpunkte wie in Archicad: rund und schwarz, bewegliche pink als Raute, Häkchen als Mauszeiger.", "Hotspots as in Archicad: round and black, moving ones as pink diamonds, a check mark as the pointer."),
        ('', 'NEU · 11', 'NEW · 11', "Add-on PolyOperations; Schalen und SWEEPGROUP; Makro-Rückgaben und Array-Parameter wie in Archicad gemessen.", "PolyOperations add-on; shells and SWEEPGROUP; macro returns and array parameters as measured in Archicad."),
        ('', 'NEU · 08', 'NEW · 08', "Weitere Bibliotheken eingebunden; Makro-Bilder aus der Archicad-Bibliothek.", "More libraries added; macro pictures from the Archicad library."),
    ]
    items_new = [
        ('', 'KAP · 04', 'CH · 04', "Profile: Auswahl mit Vorschaubild; Handlauf der Treppe mit eigenem Profil, Geometrie wie in Archicad gemessen.", "Profiles: choice with a preview; stair handrail with its own profile, geometry as measured in Archicad."),
        ('', 'KAP · 09', 'CH · 09', "VS Code: Dialog, 3D und Grundriss übereinander, einzeln schaltbar; Klick zur Quelle auch im Grundriss; eingebettete Dialogbilder.", "VS Code: dialog, 3D and floor plan stacked, each switchable; click to the source in the floor plan too; embedded dialog pictures."),
        ('', 'KAP · 08', 'CH · 08', "Geschützte GSM über die Library-XML; Textdateien der Bibliothek (z. B. eine Makroliste).", "Protected GSM via the library XML; text files of the library (e.g. a macro list)."),
        ('', 'KAP · 04', 'CH · 04', "Türen und Fenster: Wandöffnung im Grundriss wie Archicad, mit Anschlägen.", "Doors and windows: wall opening in the floor plan as in Archicad, with rebates."),
        ('', 'KAP · 16', 'CH · 16', "Darstellung wie Archicad: Längskanten von TUBE, saubere Kanten an Gruppen und Schnitten, Glas durchsichtig; doppelter DEFINE-Name ist ein Fehler.", "Display as in Archicad: TUBE side edges, clean edges on groups and cuts, glass see-through; a DEFINE name twice is an error."),
        ('', 'KAP · 12', 'CH · 12', "Automatischer Oberflächentest mit Tablet und Handy; Upload als ganzes Paket.", "Automatic interface test with tablet and phone; upload as a whole package."),
    ]
    items = [
        ('', 'KAP · 04', 'CH · 04', "Neue Oberfläche: Bereiche links, Werkzeuge über der Ansicht, Hell/Dunkel, Verlauf, Bemaßung, Tastaturkürzel.", "New interface: areas on the left, tools above the view, light/dark, history, dimensions, keyboard shortcuts."),
        ('', 'KAP · 16', 'CH · 16', "Anhang: alle unterstützten GDL-Befehle, geordnet wie im Kompendium selfGDL.de.", "Appendix: all supported GDL commands, ordered as in the compendium selfGDL.de."),
        ('', 'KAP · 05', 'CH · 05', "Hotspots einblenden; blaue im Grundriss ziehen, freie Punkte mit zwei Parametern.", "Show hotspots; drag blue ones in the floor plan, free points with two parameters."),
        ('', 'KAP · 09', 'CH · 09', "Live-Vorschau als VS-Code-Erweiterung: Objekt neben dem Editor, Meldungen in der Skriptzeile.", "Live preview as a VS Code extension: object next to the editor, messages at the script line."),
        ('', 'KAP · 10', 'CH · 10', "Ordner öffnen (Quellordner und HSF), eine Stunde auf dem Server.", "Open folder (source folder and HSF), kept on the server for one hour."),
        ('', 'KAP · 08', 'CH · 08', "Import ganzer Projekte, alte Struktur, GSM ohne Quelle per LP_XMLConverter.", "Import whole projects, old layout, GSM without source via LP_XMLConverter."),
        ('', 'KAP · 11', 'CH · 11', "30 Befehle: Flächen, Primitive, SLAB, ELBOW, Gruppen, WALL…2; Bereich Hinweise.", "30 commands: faces, primitives, SLAB, ELBOW, groups, WALL…2; Hints area."),
        ('', 'KAP · 06', 'CH · 06', "Licht mit Schatten, Export als PNG und maßstäbliches PDF.", "Lighting with shadows, export as PNG and true-scale PDF."),
        ('', 'KAP · 07', 'CH · 07', "Einbettung per GSM-Name, Vorschau in GDL-Referenzen, Hell/Dunkel.", "Embedding by GSM name, preview in GDL references, light/dark."),
    ]
    row = lambda c, d, e, td, te: f'<div class="{c}"><span>{(d if de else e)}</span><p>{(td if de else te)}</p></div>'
    log_059 = ''.join(row(*it) for it in items_059)
    log_058 = ''.join(row(*it) for it in items_058)
    log_056 = ''.join(row(*it) for it in items_056)
    log_055 = ''.join(row(*it) for it in items_055)
    log_040 = ''.join(row(*it) for it in items_040)
    log_030 = ''.join(row(*it) for it in items_030)
    log_new = ''.join(row(*it) for it in items_new)
    log_items = ''.join(row(*it) for it in items)
    out.append(page(lang, LAST, f'''
    <h2 class="chapter">{L("Was sich geändert hat", "What has changed")}</h2>
    <p class="lead">{L("Jede Zeile nennt einen Schwerpunkt und das Kapitel, in dem er beschrieben ist. 0.5.5 fasst die Zwischenstände 0.5.0 bis 0.5.4 zusammen, 0.5.8 schließt 0.5.7 ein.", "Each line names a main feature and the chapter describing it. 0.5.5 sums up the interim versions 0.5.0 to 0.5.4, 0.5.8 includes 0.5.7.")}</p>
    <div class="log">
      <div class="log__ver">
        <div><h4>{VERSION}</h4><time>{DATE}</time><span class="new">{L("AKTUELL", "CURRENT")}</span></div>
        <div class="log__items">{log_059}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.5.8</h4><time>18.12.2026</time></div>
        <div class="log__items">{log_058}</div>
      </div>
    </div>
''', L("Versionshistorie · Fortsetzung", "Version history · continued")))
    out.append(page(lang, LAST, f'''
    <h2 class="chapter">{L("Frühere Versionen", "Earlier versions")}</h2>
    <div class="log">
      <div class="log__ver">
        <div><h4>0.5.6</h4><time>19.10.2026</time></div>
        <div class="log__items">{log_056}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.5.5</h4><time>19.10.2026</time></div>
        <div class="log__items">{log_055}</div>
      </div>
    </div>
''', L("Versionshistorie · Fortsetzung", "Version history · continued")))
    out.append(page(lang, LAST, f'''
    <h2 class="chapter">{L("Erste Ausgaben", "First editions")}</h2>
    <div class="log">
      <div class="log__ver">
        <div><h4>0.4.0</h4><time>10.10.2026</time></div>
        <div class="log__items">{log_040}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.3.0</h4><time>10.10.2026</time></div>
        <div class="log__items">{log_030}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.2.0</h4><time>09.10.2026</time></div>
        <div class="log__items">{log_new}</div>
      </div>
    </div>
''', L("Versionshistorie · Fortsetzung", "Version history · continued")))
    out.append(page(lang, LAST, f'''
    <h2 class="chapter">{L("Erste Ausgabe und Support", "First edition and support")}</h2>
    <div class="log">
      <div class="log__ver">
        <div><h4>0.1.0</h4><time>08.10.2026</time></div>
        <div class="log__items">{log_items}</div>
      </div>
    </div>
    <div class="section section--soft"><div class="duo">
      <div><div class="section__label">SUPPORT</div><p>{L("Per E-Mail an viewer@suehlo.de.", "By e-mail to viewer@suehlo.de.")}</p></div>
      <div><div class="section__label">{L("DIESES HANDBUCH", "THIS MANUAL")}</div><p>{L(f"Deutsche Fassung {VERSION}, Stand {DATE}. Die englische Fassung erscheint als eigenes Dokument <span class=\"mono\">GDL-Viewer_Manual_EN</span>.", f"English version {VERSION}, as of {DATE}. The German version is a separate document <span class=\"mono\">GDL-Viewer_Handbuch_DE</span>.")}</p></div>
    </div></div>
''', L("Versionshistorie · GDL Viewer", "Version history · GDL Viewer")))

    out[1] = out[1].replace('__TOC_ROWS__', toc_rows(lang, out))
    title = f'{OBJ} {VERSION} — {L("Handbuch", "Manual")}'
    head = re.sub(r'<title>.*?</title>', f'<title>{title}</title>', HEAD).replace('<html lang="de">', f'<html lang="{lang}">')
    return head + '<body>\n\n' + '\n'.join(out) + '\n</body>\n</html>\n'


if __name__ == '__main__':
    for lang, name in (('de', 'GDL-Viewer_Handbuch_DE.html'), ('en', 'GDL-Viewer_Manual_EN.html')):
        (HERE / name).write_text(build(lang), encoding='utf-8')
        print('→', name)
