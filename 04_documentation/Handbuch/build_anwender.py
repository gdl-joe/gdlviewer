#!/usr/bin/env python3
"""Builds the user manual (GDL-Viewer_Anwender_Handbuch_DE.html, GDL-Viewer_User_Manual_EN.html):
only what someone needs who uses the viewer on a web page or as the app GDL Viewer — no server, no VS Code.
Building blocks, pictures and version come from build_handbuch.py (the manual for developers and operators).

Then set the links of the table of contents and print each HTML file to PDF (Chromium, headless).
"""

import re

import build_handbuch as hb
from build_handbuch import HERE, OBJ, VERSION, DATE, T, box, fig, table, steps, cols, P, bullets, kv, newbar

# chapter list of this manual; page(), tabs() and the running heads read it from build_handbuch
CHAPTERS = [
    ('01', T('Überblick', 'Overview'), T('Was der Viewer zeigt, Browser oder App', 'What the viewer shows, browser or app'), False),
    ('02', T('Schnellstart', 'Quick start'), T('Objekt wählen, einstellen, ansehen', 'Choose, adjust, view an object'), False),
    ('03', T('Bedienung', 'Using the viewer'), T('Bereiche, Panel, Werkzeuge, Sprache', 'Areas, panel, tools, language'), False),
    ('04', T('Fangpunkte', 'Hotspots'), T('Werte im Grundriss ziehen', 'Drag values in the floor plan'), False),
    ('05', T('Licht und Export', 'Lighting and export'), T('Sonne, Schatten, Spiegelungen, PNG, PDF, 3D', 'Sun, shadows, reflections, PNG, PDF, 3D'), False),
    ('06', T('Eigene Objekte öffnen', 'Opening your own objects'), T('In der App und im Browser', 'In the app and in the browser'), True),
    ('07', T('Grenzen und Hinweise', 'Limits and hints'), T('Was der Viewer nicht zeigt', 'What the viewer does not show'), False),
    ('08', T('Kurzreferenz', 'Quick reference'), T('Maus, Tastatur, App', 'Mouse, keyboard, app'), False),
    ('09', T('Lieferumfang, Lizenz, Kontakt', 'Scope, licence, contact'), T('Voraussetzungen, AGPL-3.0', 'Requirements, AGPL-3.0'), False),
    ('10', T('Versionshistorie und Support', 'Version history and support'), T('Was neu ist', 'What is new'), False),
]
hb.CHAPTERS = CHAPTERS
hb.TAB_KEYS = [c[0] for c in CHAPTERS]
hb.LAST = CHAPTERS[-1][0]
page = hb.page


def build(lang):
    de = lang == 'de'
    L = lambda d, e: d if de else e
    out = []

    # ---- cover
    out.append(f'''<section class="page">
  <div class="cover__top"><span class="wordmark">GDL Viewer</span><span class="cover__kicker">{L("GDL OHNE ARCHICAD", "GDL WITHOUT ARCHICAD")}</span></div>
  <div class="cover__art"><img src="assets/viewer-licht.png" alt="{L("GDL Viewer mit einem Lüftungsrohr", "GDL Viewer showing a roof vent pipe")}"></div>
  <div class="cover__title">
    <div class="cover__label">{L("ANWENDERHANDBUCH", "USER MANUAL")}</div>
    <h1>{OBJ}</h1>
    <div class="cover__rule"></div>
    <p class="cover__claim">{L("Archicad-Objekte ansehen und einstellen: 3D, Grundriss und der Einstellungsdialog wie in Archicad — im Browser oder als App, ohne Archicad.",
                              "View and adjust Archicad objects: 3D, floor plan and the settings dialog as in Archicad — in the browser or as an app, without Archicad.")}</p>
    <p class="cover__note">{L("Für alle, die den Viewer auf einer Webseite oder als App GDL Viewer auf dem eigenen Rechner benutzen. Server und VS-Code-Erweiterung beschreibt das Handbuch für Entwickler und Betreiber.",
                             "For everyone using the viewer on a web page or as the app GDL Viewer on their own computer. Server and VS Code extension are described in the manual for developers and operators.")}</p>
  </div>
  <dl class="specs">
    <div><dt>VERSION</dt><dd>{VERSION}</dd></div>
    <div><dt>{L("STAND", "DATE")}</dt><dd>{DATE}</dd></div>
    <div><dt>BROWSER</dt><dd>{L("aktuell, mit WebGL", "current, with WebGL")}</dd></div>
    <div><dt>APP</dt><dd>macOS · Windows</dd></div>
  </dl>
  <div class="newbar"><span class="new">{L("NEU IN", "NEW IN")} {VERSION}</span>
    <span>{L("App: einen Ordner einfach auf das Fenster ziehen, um ihn als Hauptordner zu verwenden — dazu fehlende Türdrücker, Becken und Seitenknöpfe im Dialog korrigiert.",
             "App: simply drag a folder onto the window to use it as the main folder — plus missing door handles, basins and page buttons in the dialog corrected.")}</span></div>
</section>
''')

    # ---- contents (rows are linked by handbuch_toc_links.py)
    rows = '__TOC_ROWS__'  # filled in at the end (hb.toc_rows)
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
    <p class="lead">{L("Der GDL Viewer zeigt ein Archicad-Objekt so, wie es in Archicad aussieht — und Sie können es einstellen wie dort: Maße, Ausführung, Materialien.",
                      "The GDL Viewer shows an Archicad object as it looks in Archicad — and you can adjust it as you would there: sizes, design, materials.")}</p>
    {cols(P(L("Jede Änderung im Einstellungsdialog rechnet der Server mit den Skripten des Objekts neu; der Browser zeigt das Ergebnis als 3D-Modell und als Grundriss. Es ist dieselbe Rechnung, die Archicad ausführt — keine Nachbildung des Aussehens.",
              "The server recalculates every change in the settings dialog with the object's scripts; the browser shows the result as a 3D model and as a floor plan. It is the same calculation Archicad runs — not an imitation of its look.")),
           P(L("Im Browser brauchen Sie dafür nur einen aktuellen Browser. Das Objekt selbst, also die Archicad-Datei, verlässt den Server nicht: Zum Arbeiten in Archicad erhalten Sie es beim Anbieter. Eigene Bibliotheken zeigt die App <strong>GDL Viewer</strong> (nächste Seite).",
               "In the browser all you need is a current browser. The object itself, the Archicad file, never leaves the server: to work with it in Archicad, you get it from the provider. Your own libraries are shown by the app <strong>GDL Viewer</strong> (next page).")))}
    {fig("viewer-uebersicht.png", "Abb. 01.1" if de else "Fig. 01.1", L("Lüftungsrohr im Viewer: links der Einstellungsdialog wie in Archicad, rechts das 3D-Modell.", "Roof vent pipe in the viewer: the settings dialog as in Archicad on the left, the 3D model on the right."))}
''', L("01 Überblick · Archicad-Objekte im Browser", "01 Overview · Archicad objects in the browser")))
    out.append(page(lang, '01', f'''
    <h2 class="chapter">{L("Im Browser oder als App", "In the browser or as an app")}</h2>
    <p class="lead">{L("Beide zeigen dieselbe Oberfläche und rechnen gleich. Der Unterschied liegt darin, woher die Objekte kommen.",
                      "Both show the same interface and calculate the same way. The difference is where the objects come from.")}</p>
    {table(L("ZWEI WEGE", "TWO WAYS"), ["", "BROWSER", "APP GDL VIEWER"], [
        (L("Wo", "Where"), L("auf einer Webseite oder unter einem Link", "on a web page or under a link"), L("auf dem eigenen Rechner, macOS oder Windows", "on your own computer, macOS or Windows")),
        (L("Objekte", "Objects"), L("die Sammlungen, die der Anbieter freigibt", "the collections the provider releases"), L("Ihre eigenen Bibliotheken aus einem Hauptordner", "your own libraries from a main folder")),
        ("Installation", L("keine", "none"), L("einmal, mit DMG bzw. Setup", "once, with a DMG or setup")),
        ("Formate", "—", L("Quellordner, HSF, Library-XML; GSM, LCF und .libpack mit dem LP_XMLConverter (aus Archicad oder von Graphisoft)", "source folders, HSF, library XML; GSM, LCF and .libpack with the LP_XMLConverter (from Archicad or from Graphisoft)")),
        (L("Texturen", "Textures"), L("Archicad 27, mitgeliefert", "Archicad 27, included"), L("Archicad 27, mitgeliefert", "Archicad 27, included")),
    ])}
    {fig(L("viewer-app.png", "viewer-app-en.png"), "Abb. 01.2" if de else "Fig. 01.2", L("Die App: über der Auswahl „Objekt wählen“, daneben „Öffnen“ für den Hauptordner.", "The app: “Choose object” above the selection, next to it “Open” for the main folder."))}
''', L("Weiter mit 02 Schnellstart →", "Next: 02 Quick start →")))

    # ---- 02 quick start
    out.append(page(lang, '02', f'''
    <h2 class="chapter">{L("In fünf Schritten zum eigenen Stand", "Your own configuration in five steps")}</h2>
    {steps([
        (1, L("Objekt wählen", "Choose an object"), L("Unter <strong>Objekt wählen</strong> oben im Panel: als Liste oder als Baum mit Vorschaubildern (Abb. 02.1). Die Suche findet Namen und Sammlungen. In der App zuerst den Hauptordner wählen (Kapitel 06).", "Under <strong>Choose object</strong> at the top of the panel: as a list or as a tree with preview pictures (Fig. 02.1). The search finds names and collections. In the app, choose the main folder first (chapter 06).")),
        (2, L("Einstellen", "Adjust"), L("Werte im Dialog ändern — das Modell rechnet sofort neu. Seiten blättern Sie mit ◀ ▶ wie in Archicad.", "Change values in the dialog — the model recalculates at once. Turn pages with ◀ ▶ as in Archicad.")),
        (3, L("Ansehen", "View"), L("Linke Maustaste dreht, das Rad zoomt, die rechte Taste verschiebt. F passt das Objekt ins Fenster ein.", "The left mouse button rotates, the wheel zooms, the right button pans. F fits the object into the window.")),
        (4, L("Grundriss", "Floor plan"), L("„Grundriss“ in der Werkzeugleiste zeigt das 2D-Symbol wie in Archicad, mit Fangpunkten zum Ziehen (Kapitel 04).", "“Floor plan” in the toolbar shows the 2D symbol as in Archicad, with hotspots to drag (chapter 04).")),
        (5, L("Festhalten", "Keep it"), L("Export speichert Bild, PDF oder 3D-Datei — oder einen Link, der genau diesen Stand wieder öffnet (Kapitel 05).", "Export saves a picture, PDF or 3D file — or a link that opens exactly this state again (chapter 05).")),
    ])}
    {fig("viewer-baum.png", "Abb. 02.1" if de else "Fig. 02.1", L("Objektauswahl als Baum: Bibliothek, Ordner, Objekt mit Vorschaubild.", "Object choice as a tree: library, folder, object with its preview picture."), 'half')}
    {fig("viewer-tuer.png", "Abb. 02.2" if de else "Fig. 02.2", L("Innentür mit Holzzarge: Türen und Fenster stehen in einem Wandstück.", "Interior door with wooden frame: doors and windows stand in a piece of wall."), 'half')}
''', L("Weiter mit 03 Bedienung →", "Next: 03 Using the viewer →")))

    # ---- 03 operation (2 pages)
    out.append(page(lang, '03', f'''
    <h2 class="chapter">{L("Die Oberfläche", "The interface")}</h2>
    <p class="lead">{L("Links die Bereiche, daneben das Panel mit dem Einstellungsdialog, rechts die Ansicht mit schwebenden Werkzeugen.", "Areas on the left, next to them the panel with the settings dialog, the view with floating tools on the right.")}</p>
    {fig("viewer-uebersicht.png", "Abb. 03.1" if de else "Fig. 03.1", L("Bedienelemente des Viewers.", "Controls of the viewer."), 'tall',
         pins=[(1, '5.6%', '8%'), (2, '36%', '3%'), (3, '34%', '14.5%'), (4, '41.5%', '25%'), (5, '55.5%', '4%'), (6, '89.5%', '8%'), (7, '95%', '93%'), (8, '52%', '98.4%')],
         items=[(1, L("Bereiche: Oberfläche, Parameter, Hinweise, Verlauf, Info", "Areas: interface, parameters, hints, history, info")),
                (2, L("Objekt wählen (Liste oder Baum, mit Suche) · Öffnen (Kapitel 06) · Panel einklappen", "Choose object (list or tree, with search) · Open (chapter 06) · fold the panel")),
                (3, L("Seiten wie in Archicad: zurück, weiter, übergeordnete Seite, Seitenliste · Vorgabewerte", "Pages as in Archicad: back, forward, parent page, page list · defaults")),
                (4, L("Einstellungsdialog des Objekts", "Settings dialog of the object")),
                (5, L("Rückgängig, 3D / Grundriss, Schnitt, Lage, Einpassen, Export", "Undo, 3D / floor plan, section, position, fit, export")),
                (6, L("Anzeige: Wand, Hotspots, Bemaßung, Licht", "Display: wall, hotspots, dimensions, light")),
                (7, L("Vergrößern, verkleinern", "Zoom in, zoom out")),
                (8, L("Statusleiste: Körper, Rechenzeit, Hinweise", "Status bar: bodies, calculation time, hints"))])}
''', L("03 Bedienung · Überblick", "03 Using the viewer · overview")))
    out.append(page(lang, '03', f'''
    <h2 class="chapter">{L("Bereiche und Werkzeuge", "Areas and tools")}</h2>
    {table(L("BEREICHE (LINKE LEISTE)", "AREAS (LEFT BAR)"), [L("BEREICH", "AREA"), L("INHALT", "CONTENT")], [
        (L("Oberfläche", "Interface"), L("Der Einstellungsdialog wie in Archicad: Seiten mit ◀ ▶, Sprung zur übergeordneten Seite und Seitenliste, Vorgabewerte; Auswahl von Materialien, Schraffuren und Profilen mit Vorschau.", "The settings dialog as in Archicad: pages with ◀ ▶, jump to the parent page and page list, defaults; choice of materials, fills and profiles with a preview.")),
        ("Parameter", L("Alle Werte als Tabelle; Suche (Taste /), Filter „Geändert“, Vorgabewerte daneben und einzeln zurücksetzen.", "All values as a table; search (key /), filter “changed”, defaults beside the values and reset one by one.")),
        (L("Hinweise", "Hints"), L("Meldungen des Objekts, wenn etwas nicht gerechnet werden konnte.", "Messages of the object when something could not be calculated.")),
        (L("Verlauf", "History"), L("Jede Änderung mit Uhrzeit, alt → neu; Rückgängig stellt den ganzen Stand davor wieder her.", "Every change with its time, old → new; undo restores the whole state before it.")),
        ("Info", L("Name, Bibliothek und Art des Objekts; vom Objekt erzeugte Dateien (z. B. Listen) zum Herunterladen.", "Name, library and kind of the object; files the object creates (e.g. lists) for download.")),
        (L("Leiste unten", "Bottom of the bar"), L("Hell/Dunkel, Tastaturkürzel, dieses Handbuch (Buch-Symbol); unter dem Zahnrad Kanten im 3D und die <strong>Sprache</strong>. Texte der Objekte bleiben, wie sie sind.", "Light/dark, keyboard shortcuts, this manual (book icon); under the gear 3D edges and the <strong>language</strong>. Texts of the objects stay as they are.")),
    ])}
    {table(L("WERKZEUGE (ANSICHT)", "TOOLS (VIEW)"), [L("ELEMENT", "ELEMENT"), L("WIRKUNG", "EFFECT")], [
        ("3D / " + L("Grundriss", "Floor plan"), L("Ansicht umschalten; der Viewer beginnt mit 3D, bei reinen 2D-Objekten mit dem Grundriss.", "Switch the view; the viewer starts with 3D, with 2D-only objects with the floor plan.")),
        (L("Schnitt", "Section"), L("Waagerechter und senkrechter Schnitt im 3D; Ebene am Pfeil ziehen.", "Horizontal and vertical section in 3D; drag the plane by its arrow.")),
        (L("Lage, Wandaufbau", "Position, wall build-up"), L("Nur Türen und Fenster: gespiegelt, gedreht, Anschlagseite, Brüstungshöhe · sieben Wandaufbauten.", "Doors and windows only: mirrored, rotated, reveal side, sill height · seven wall build-ups.")),
        (L("Einpassen · Export", "Fit · Export"), L("Auf das Objekt zoomen · Bilder, PDF, 3D-Dateien, Link (Kapitel 05).", "Zoom to the object · pictures, PDF, 3D files, link (chapter 05).")),
        (L("Wand · Hotspots", "Wall · Hotspots"), L("Wandstück ein/aus · Fangpunkte zeigen, pinke ziehen (Kapitel 04).", "Wall piece on/off · show hotspots, drag pink ones (chapter 04).")),
        (L("Bemaßung · Licht", "Dimensions · Light"), L("Türen/Fenster Breite × Höhe, sonst die Außenmaße · Sonne, Schatten (Kapitel 05).", "Doors/windows width × height, otherwise the overall size · sun, shadows (chapter 05).")),
    ])}
    {box('info', "INFO", L("Auf anderen Webseiten ist der Viewer oft schlanker eingebettet: nur Oberfläche, Parameter und Info, die Statusleiste nur bei Problemen; in GDL-Referenzen nur Ansicht und aufklappbare Einstellungen. Was dort zu sehen ist, funktioniert wie hier beschrieben.", "On other web pages the viewer is often embedded in a slimmer form: interface, parameters and info only, the status bar only for problems; in GDL references only the view and fold-out settings. What you see there works as described here."))}
''', L("Weiter mit 04 Fangpunkte →", "Next: 04 Hotspots →")))

    # ---- 04 hotspots
    out.append(page(lang, '04', f'''
    <h2 class="chapter">{L("Werte im Grundriss ziehen", "Dragging values in the floor plan")}</h2>
    {cols(P(L("Mit <strong>Hotspots</strong> im Anzeige-Stack rechts oben (Taste H) erscheinen die Fangpunkte des Objekts — wie in Archicad: gewöhnliche <strong>rund und schwarz</strong>, solche, die einen Wert steuern, als <strong>pinke Raute</strong>. Über einem solchen Punkt wird der Mauszeiger zum Häkchen.",
              "With <strong>Hotspots</strong> in the display stack at the top right (key H) the object's hotspots appear — as in Archicad: plain ones <strong>round and black</strong>, those controlling a value as a <strong>pink diamond</strong>. Over such a point the pointer turns into a check mark."),
            L("Ziehen Sie den Punkt, zeigt der Viewer den neuen Wert an <span class=\"cn\">1</span>; beim Loslassen rechnet das Objekt neu.",
              "Drag the point and the viewer shows the new value <span class=\"cn\">1</span>; on release the object recalculates.")),
           P(L("Längen bewegen sich auf ihrer Richtung, Winkel auf dem Bogen. Liegen zwei Längen auf demselben Punkt, wird er zur <strong>pinken Scheibe</strong> und frei beweglich — beide Werte ändern sich gemeinsam.",
               "Lengths move along their direction, angles along the arc. If two lengths share one point it becomes a <strong>pink disc</strong> and moves freely — both values change together."),
             L("Im 3D-Fenster lassen sich die pinken Fangpunkte ebenfalls ziehen.", "The pink hotspots can be dragged in the 3D window as well.")))}
    {fig("viewer-fangpunkte.png", "Abb. 04.1" if de else "Fig. 04.1", L("Hotspots eingeschaltet: Die beweglichen Fangpunkte des Lüftungsrohrs erscheinen pink; gezogen wird im 3D-Fenster.", "Hotspots switched on: the moving hotspots of the roof vent pipe appear in pink; they are dragged in the 3D window."))}
    {box('tip', L("TIPP", "TIP"), L("Rückgängig (Strg Z) nimmt auch einen gezogenen Wert zurück.", "Undo (Ctrl Z) also takes back a dragged value."))}
''', L("Weiter mit 05 Licht und Export →", "Next: 05 Lighting and export →")))

    # ---- 05 light & export
    out.append(page(lang, '05', f'''
    <h2 class="chapter">{L("Licht, Schatten und Ausgabe", "Light, shadows and output")}</h2>
    {cols(P(L("<strong>Licht</strong> im Anzeige-Stack bietet zwei Vorgaben: „Archicad (weich)“ entspricht dem 3D-Fenster von Archicad, „Sonne mit Schatten“ setzt eine Sonne mit Schlagschatten auf den Boden. Richtung, Höhe und Lichtstärken lassen sich einstellen; die Taste L schaltet die Schatten.",
              "<strong>Light</strong> in the display stack offers two presets: “Archicad (soft)” matches Archicad's 3D window, “Sun with shadows” adds a sun casting shadows onto the ground. Direction, elevation and intensities can be set; the key L switches the shadows."),
            L("<strong>Spiegelungen</strong> (im selben Fenster, Vorgabe an): Glas, Wasser, Metall und Lack spiegeln eine weiche Umgebung — so stark, wie es das Material in Archicad vorsieht.",
              "<strong>Reflections</strong> (in the same pop-up, on by default): glass, water, metal and lacquer mirror soft surroundings — as strongly as the material in Archicad intends.")),
           P(L("<strong>Export</strong> (blauer Knopf) liefert 3D und Grundriss als PNG oder PDF. Das Grundriss-PDF ist <strong>maßstäblich</strong>: 1:50 auf dem kleinsten passenden Blatt von A4 bis A1, sonst 1:100 bis 1:500, mit Schriftfeld.",
              "<strong>Export</strong> (blue button) delivers 3D and floor plan as PNG or PDF. The floor plan PDF is <strong>true to scale</strong>: 1:50 on the smallest fitting sheet from A4 to A1, otherwise 1:100 to 1:500, with a title block."),
             L("Das 3D-Modell gibt es als Datei (glTF, USDZ, OBJ, STL, PLY, in Metern). Der <strong>Link</strong> öffnet genau Ihren Stand wieder — zum Weitergeben oder für später.",
               "The 3D model is available as a file (glTF, USDZ, OBJ, STL, PLY, in metres). The <strong>link</strong> opens exactly your state again — to pass on or for later.")))}
    {fig(L("viewer-spiegelungen.png", "viewer-spiegelungen-en.png"), "Abb. 05.1" if de else "Fig. 05.1", L("Lüftungsrohr mit eingeschalteten Spiegelungen, daneben das Licht-Fenster.", "Roof vent pipe with reflections switched on, next to it the light pop-up."), 'half')}
    {fig("export-grundriss-pdf.png", "Abb. 05.2" if de else "Fig. 05.2", L("Grundriss-PDF des Lüftungsrohrs, maßstäblich auf A4 quer, unten das Schriftfeld.", "Floor plan PDF of the roof vent pipe, to scale on A4 landscape, title block at the bottom."), 'half')}
''', L("Weiter mit 06 Eigene Objekte →", "Next: 06 Your own objects →")))

    # ---- 06 your own objects: app (main folder) and browser (open, where switched on)
    out.append(page(lang, '06', f'''
    <h2 class="chapter">{L("In der App: der Hauptordner", "In the app: the main folder")}</h2>
    {newbar(lang, "Hauptordner per Drag & Drop.", "Main folder by drag and drop.")}
    {steps([
        (1, L("Installieren", "Install"), L("macOS: DMG öffnen, GDL Viewer in den Ordner Programme ziehen. Windows: Setup ausführen.", "macOS: open the DMG, drag GDL Viewer into the Applications folder. Windows: run the setup.")),
        (2, L("Hauptordner wählen", "Choose the main folder"), L("Beim ersten Start fragt die App danach; später Datei → Hauptordner wählen (⌘O), der Knopf <strong>Öffnen</strong> — oder den Ordner aus dem Finder bzw. Explorer auf das Fenster ziehen und die Rückfrage bestätigen.", "On first start the app asks for it; later File → Choose main folder (⌘O), the <strong>Open</strong> button — or drag the folder from Finder or Explorer onto the window and confirm the question.")),
        (3, L("Einlesen lassen", "Let it read"), L("Titelleiste und Programmsymbol zeigen den Fortschritt, die Objektwahl füllt sich nach und nach. Änderungen liest die App von selbst nach.", "Title bar and program icon show the progress, the object choice fills up step by step. The app reads changes on its own.")),
    ])}
    {table(L("WAS AUS DEM HAUPTORDNER WIRD", "WHAT BECOMES OF THE MAIN FOLDER"), [L("IM HAUPTORDNER", "IN THE MAIN FOLDER"), L("IN DER OBJEKTWAHL", "IN THE OBJECT CHOICE")], [
        (L("Unterordner", "Subfolder"), L("je eine Sammlung; enthält der Hauptordner selbst Objekte, ist er eine Sammlung", "one collection each; if the main folder holds objects itself, it is one collection")),
        (L("Name mit _ oder . vorn", "Name starting with _ or ."), L("ausgelassen", "skipped")),
        (L("Quellordner, HSF, Library-XML", "Source folders, HSF, library XML"), L("immer lesbar", "always readable")),
        (L("GSM, LCF", "GSM, LCF"), L("nur mit dem LP_XMLConverter — aus dem installierten Archicad oder als Download (siehe unten)", "only with the LP_XMLConverter — from the installed Archicad or as a download (see below)")),
        (L("Bibliothekspaket .libpack", "Library package .libpack"), L("ebenso; die Pakete, die es braucht, holt die App aus dem Hauptordner oder aus Archicad. Namen und Texte in Ihrer Sprache", "likewise; the packages it needs come from the main folder or from Archicad. Names and texts in your language")),
    ])}
    {box('info', "INFO", L("Die <strong>Texturen</strong> der Archicad-27-Materialien bringt die App mit. Ist Archicad installiert, sucht sie beim Start zusätzlich in dessen Bibliothek — beim ersten Mal in rund 25 Sekunden. Der Hauptordner wird nur gelesen, nie verändert. Namen und Sichtbarkeit der Sammlungen legt Datei → Sammlungen verwalten (⌘2) fest.",
                           "The app comes with the <strong>textures</strong> of the Archicad 27 surfaces. If Archicad is installed, it also searches its library at start-up — about 25 seconds the first time. The main folder is only read, never changed. File → Manage collections (⌘2) sets names and visibility of the collections."))}
    {box('info', "LP_XMLCONVERTER", L("Ohne Archicad gibt es den Converter kostenlos von Graphisoft unter <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a> (Releases). Laden Sie ihn dort herunter und wählen Sie ihn unter Einstellungen → LP_XMLConverter oder Datei → LP_XMLConverter wählen. Er liegt der App nicht bei, weil die Lizenz von Graphisoft die Weitergabe nicht erlaubt.",
                           "Without Archicad, Graphisoft offers the converter free of charge at <a class=\"mono\" href=\"https://github.com/GRAPHISOFT/archicad-api-devkit/releases\">github.com/GRAPHISOFT/archicad-api-devkit</a> (Releases). Download it there and choose it under Settings → LP_XMLConverter or File → Choose LP_XMLConverter. It is not shipped with the app, as Graphisoft's licence does not allow passing it on."))}
''', L("06 Eigene Objekte · App", "06 Your own objects · app")))
    out.append(page(lang, '06', f'''
    <h2 class="chapter">{L("Im Browser: Öffnen", "In the browser: Open")}</h2>
    <p class="lead">{L("Manche Viewer im Browser bieten neben der Objektwahl den Knopf <strong>Öffnen</strong>. Damit sehen Sie eigene GDL-Objekte an — ohne Archicad und ohne Installation.",
                      "Some viewers in the browser offer an <strong>Open</strong> button next to the object choice. With it you view your own GDL objects — without Archicad and without installing anything.")}</p>
    {steps([
        (1, L("Ordner wählen", "Choose a folder"), L("Ein Objekt oder eine ganze Bibliothek mit Makros, als Quellordner oder HSF (Tabelle).", "One object or a whole library with macros, as a source folder or HSF (table).")),
        (2, L("Ansehen und prüfen", "View and check"), L("Das Objekt erscheint wie jedes andere; Meldungen nennen Skript und Zeile.", "The object appears like any other; messages name script and line.")),
    ])}
    {table(L("FORMATE", "FORMATS"), [L("FORMAT", "FORMAT"), L("ERKANNT AN", "RECOGNISED BY")], [
        (L("Quellordner", "Source folder"), "1-Master-Script.gdl … 8-Backward-Script.gdl, Parameters.xml"),
        ("HSF", "scripts/1d.gdl, 2d.gdl, 3d.gdl …, paramlist.xml, libpartdata.xml"),
    ], mono_cols=(1,))}
    {kv([(L("Größe je Ordner", "Size per folder"), "10 MB · 600 " + L("Dateien", "files")), (L("Aufbewahrung", "Kept for"), L("1 Stunde, dann gelöscht", "1 hour, then deleted"))])}
    {box('info', "INFO", L("Der Browser schickt nur Skripte, Parameterlisten und Bilder an den Server. Kompilierte <span class=\"mono\">.gsm</span> lassen sich hier nicht öffnen — dafür gibt es die App. Fehlt der Knopf, hat der Betreiber die Funktion nicht freigeschaltet.", "The browser sends only scripts, parameter lists and pictures to the server. Compiled <span class=\"mono\">.gsm</span> files cannot be opened here — that is what the app is for. If the button is missing, the operator has not switched the function on."))}
''', L("Weiter mit 07 Grenzen →", "Next: 07 Limits →")))

    # ---- 07 limits
    out.append(page(lang, '07', f'''
    <h2 class="chapter">{L("Was der Viewer nicht zeigt", "What the viewer does not show")}</h2>
    {cols(P(L("Der Viewer rechnet die Skripte wie Archicad 27. Einige wenige GDL-Befehle kennt er noch nicht; was sie zeichnen würden, fehlt dann im Bild, und die Statusleiste nennt den Befehl.",
              "The viewer calculates the scripts as Archicad 27 does. A few GDL commands are not known yet; what they would draw is missing from the picture, and the status bar names the command."),
            L("Kann ein Objekt mit Ihren Werten nicht gerechnet werden, meldet die Statusleiste das. Bei frei einsehbaren Objekten und eigenen Ordnern nennt der Bereich <strong>Hinweise</strong> dazu Skript und Zeile.",
              "If an object cannot be calculated with your values, the status bar says so. For openly published objects and your own folders, the <strong>Hints</strong> area names script and line as well.")),
           bullets([L("Materialien, Stifte, Schraffuren, Linientypen und Profile sind die Standardattribute von Archicad 27, mit ihren Texturen — im Browser wie in der App.", "Surfaces, pens, fills, line types and profiles are the Archicad 27 standard attributes, with their textures — in the browser as in the app."),
                    L("Meldungen erscheinen auf Deutsch oder Englisch; Texte der Objekte bleiben, wie sie sind — außer in Bibliothekspaketen, die ihre Übersetzungen mitbringen.", "Messages appear in German or English; texts of the objects stay as they are — except in library packages, which bring their translations."),
                    L("Makros der eingebauten Archicad-Bibliothek sind gesperrt; was ein Objekt damit zeichnen würde, fehlt (Hinweis in der Statusleiste).", "Macros of Archicad's built-in library are locked; what an object would draw with them is missing (hint in the status bar)."),
                    L("Eigenschaften für Listen und Auswertungen rechnet der Viewer nicht.", "The viewer does not calculate properties for lists and schedules."),
                    L("Türen und Fenster stehen in einem Wandstück zur Ansicht; die Wand ist kein Teil des Objekts.", "Doors and windows stand in a piece of wall for viewing; the wall is not part of the object."),
                    L("Maßgeblich ist immer das Objekt in Archicad — der Viewer ist eine Vorschau.", "What counts is always the object in Archicad — the viewer is a preview.")]))}
    {fig("viewer-hinweise.png", "Abb. 07.1" if de else "Fig. 07.1", L("Bereich „Hinweise“ bei einem eigenen Objekt: Meldungen mit Skript und Zeile.", "“Hints” area for your own object: messages with script and line."), 'half')}
    {box('tip', L("TIPP", "TIP"), L("Sieht ein Objekt anders aus als erwartet, hilft eine kurze E-Mail mit dem Link aus „Export“ — er enthält genau Ihren Stand.", "If an object looks different than expected, a short e-mail with the link from “Export” helps — it holds exactly your state."))}
''', L("Weiter mit 08 Kurzreferenz →", "Next: 08 Quick reference →")))

    # ---- 08 quick reference
    out.append(page(lang, '08', f'''
    <h2 class="chapter">{L("Der Viewer auf einen Blick", "The viewer at a glance")}</h2>
    {cols(f'<div class="tblhead">{L("MAUS", "MOUSE")}</div>' + kv([(L("Linke Taste", "Left button"), L("drehen", "rotate")), (L("Rad", "Wheel"), "zoom"), (L("Rechte Taste", "Right button"), L("verschieben", "pan")), (L("Pinker Fangpunkt", "Pink hotspot"), L("Wert ziehen", "drag value"))]),
          f'<div class="tblhead">{L("TASTATUR", "KEYBOARD")}</div>' + kv([("1 · 2", L("3D · Grundriss", "3D · floor plan")), ("F", L("einpassen", "fit")), ("W · H · M", L("Wand · Hotspots · Bemaßung", "wall · hotspots · dimensions")), ("L", L("Schatten", "shadows"))]))}
    {cols(f'<div class="tblhead">{L("BEARBEITEN", "EDITING")}</div>' + kv([("/", L("Parameter suchen", "search parameters")), (L("Strg Z · Strg ⇧ Z", "Ctrl Z · Ctrl ⇧ Z"), L("rückgängig · wiederholen", "undo · redo")), ("Esc", L("schließen", "close"))]),
          f'<div class="tblhead">{L("ANZEIGE", "DISPLAY")}</div>' + kv([("T", L("hell/dunkel", "light/dark")), ("?", L("alle Tastaturkürzel", "all keyboard shortcuts"))]))}
    {table(L("APP GDL VIEWER (WINDOWS: STRG STATT ⌘)", "APP GDL VIEWER (WINDOWS: CTRL INSTEAD OF ⌘)"), [L("TASTE", "KEY"), L("WIRKUNG", "EFFECT")], [
        ("⌘O", L("Hauptordner wählen", "Choose the main folder")),
        ("⌘1 · ⌘2", L("Viewer · Sammlungen verwalten", "Viewer · manage collections")),
        ("⌘R", L("neu laden — zeigt neu eingelesene Objekte", "reload — shows objects read again")),
    ])}
    {table(L("FANGPUNKTE", "HOTSPOTS"), [L("ZEICHEN", "SIGN"), L("BEDEUTUNG", "MEANING")], [
        (L("rund, schwarz", "round, black"), L("Fangpunkt ohne Wert", "Hotspot without a value")),
        (L("Raute, pink", "diamond, pink"), L("zieht einen Wert: Länge auf ihrer Richtung, Winkel auf dem Bogen", "drags a value: length along its direction, angle along the arc")),
        (L("Scheibe, pink", "disc, pink"), L("zwei Längen auf einem Punkt, frei beweglich", "two lengths on one point, moves freely")),
    ])}
''', L("Kurzreferenz · zum Ausdrucken", "Quick reference · for printing")))

    # ---- 09 closing texts (standard order, adapted to a web application)
    out.append(page(lang, '09', f'''
    <h2 class="chapter">{L("Lieferumfang, Lizenz, Kontakt", "Scope, licence, contact")}</h2>
    <div class="section"><div class="section__label">{L("LIEFERUMFANG UND INSTALLATION", "SCOPE OF DELIVERY AND INSTALLATION")}</div>
      <div class="flow">{P(L("Im Browser öffnen Sie den Viewer über eine Webseite oder einen Link — es gibt nichts zu installieren. Die App <strong>GDL Viewer</strong> erhalten Sie als DMG für macOS oder als Setup für Windows; Server und PHP sind eingebaut.",
                             "In the browser you open the viewer from a web page or a link — there is nothing to install. The app <strong>GDL Viewer</strong> comes as a DMG for macOS or a setup for Windows; server and PHP are built in."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("SYSTEM-VORAUSSETZUNGEN", "SYSTEM REQUIREMENTS")}</div>
      <div class="flow">{P(L("Browser: aktuell, mit WebGL; geprüft unter Windows und macOS, auf Tablets bisher nicht. App: macOS ab 13 (Apple Silicon oder Intel) oder Windows 10/11 (64 Bit); Archicad oder LP_XMLConverter nur für GSM, LCF und .libpack. Am bequemsten ist die Bedienung mit Maus und Tastatur.",
                             "Browser: current, with WebGL; tested on Windows and macOS, not yet on tablets. App: macOS 13 or later (Apple Silicon or Intel) or Windows 10/11 (64-bit); Archicad or the LP_XMLConverter only for GSM, LCF and .libpack. Using it with mouse and keyboard is most comfortable."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("SPRACHVERSIONEN UND UPDATES", "LANGUAGE VERSIONS AND UPDATES")}</div>
      <div class="flow">{P(L("Oberfläche und Meldungen gibt es auf Deutsch und Englisch, dieses Handbuch ebenso; weitere Sprachen auf Anfrage. Im Browser sind keine Updates nötig — der Viewer wird zentral aktualisiert. Die App aktualisieren Sie, indem Sie die neue Fassung installieren.",
                             "Interface and messages are available in German and English, and so is this manual; further languages on request. In the browser no updates are needed — the viewer is updated centrally. You update the app by installing the new version."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("AUSSCHLÜSSE UND LIZENZ", "DISCLAIMER AND LICENCE")}</div>
      <div class="flow">{P(L("Der Viewer ist eine Vorschau; verbindlich ist das Objekt in Archicad. GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE. „Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product.“ Einzelheiten: NOTICE.md.",
                             "The viewer is a preview; the object in Archicad is what counts. GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE. Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE. \"Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the distributor. Graphisoft does not endorse this product.\" Details: NOTICE.md."),
                           L("Der Viewer ist Open Source unter der GNU Affero General Public License 3.0 (AGPL-3.0): Sie dürfen ihn nutzen, ändern und weitergeben. Die angezeigten Objekte gehören nicht dazu — für sie gelten die Bedingungen ihres Anbieters.",
                             "The viewer is open source under the GNU Affero General Public License 3.0 (AGPL-3.0): you may use, change and pass it on. The objects shown are not part of it — the terms of their provider apply to them."))}</div></div>
    <div class="section section--soft"><div class="section__label">{L("FRAGEN UND ANREGUNGEN", "QUESTIONS AND SUGGESTIONS")}</div>
      <div class="flow">{P(L("Fragen, Ideen und Verbesserungswünsche sind jederzeit willkommen. Wie nutzen Sie den Viewer, was fehlt Ihnen, was könnte einfacher sein? Schreiben Sie einfach an <strong>viewer@suehlo.de</strong>.",
                             "Questions, ideas and suggestions are always welcome. How do you use the viewer, what is missing, what could be simpler? Just write to <strong>viewer@suehlo.de</strong>."))}</div></div>
''', L("09 Lieferumfang, Lizenz, Kontakt", "09 Scope, licence, contact")))

    # ---- 10 history (first edition)
    row = lambda c, d, e, td, te: f'<div class="{c}"><span>{(d if de else e)}</span><p>{(td if de else te)}</p></div>'
    items_059 = [
        ('', 'GEÄND · 06', 'CHG · 06', "App: Der Skriptordner eines HSF-Objekts darf auch Scripte oder Skripte heißen.", "App: the scripts folder of an HSF object may also be called Scripte or Skripte."),
        ('', 'FIX · 03', 'FIX · 03', "Bildkataloge im Dialog ohne Abstand zwischen den Zellen, wie in Archicad.", "Picture catalogues in the dialog without gaps between the cells, as in Archicad."),
    ]
    items_058 = [
        ('', 'NEU · 06', 'NEW · 06', "App: einen Ordner auf das Fenster ziehen — nach einer Rückfrage wird er zum Hauptordner.", "App: drag a folder onto the window — after a question it becomes the main folder."),
        ('', 'FIX · 07', 'FIX · 07', "Türdrücker, Handlaufhalter und andere runde Rohre fehlten bei manchen Objekten; halbe Becken aus Drehkörpern standen falsch.", "Door handles, handrail brackets and other round tubes were missing in some objects; half basins made of revolved bodies were placed wrongly."),
        ('', 'FIX · 03', 'FIX · 03', "Seitenknöpfe im Dialog des Objekts blättern wie ◀ ▶.", "Page buttons in the object's dialog turn the pages like ◀ ▶."),
    ]
    items_056 = [
        ('', 'NEU · 06', 'NEW · 06', "Bibliothekspakete (.libpack) von Archicad 28–30 in der App, mit den Paketen, die sie brauchen; Namen und Texte übersetzt.", "Library packages (.libpack) of Archicad 28–30 in the app, with the packages they need; names and texts translated."),
        ('', 'GEÄND · 07', 'CHG · 07', "Grenze: Makros der eingebauten Archicad-Bibliothek.", "Limit: macros of Archicad's built-in library."),
        ('', 'GEÄND · 06', 'CHG · 06', "Einlesen deutlich schneller; die Objekte jeder fertigen Sammlung erscheinen sofort.", "Reading much faster; the objects of each finished collection appear at once."),
    ]
    items_055 = [
        ('', 'NEU · 01', 'NEW · 01', "Browser oder App: die App GDL Viewer für macOS und Windows.", "Browser or app: the app GDL Viewer for macOS and Windows."),
        ('', 'NEU · 06', 'NEW · 06', "Eigene Bibliotheken in der App: Hauptordner, Sammlungen, GSM und LCF, Texturen aus Archicad.", "Your own libraries in the app: main folder, collections, GSM and LCF, textures from Archicad."),
        ('', 'NEU · 05', 'NEW · 05', "Spiegelungen für Glas, Wasser, Metall und Lack.", "Reflections for glass, water, metal and lacquer."),
        ('', 'NEU · 03', 'NEW · 03', "Oberfläche und Meldungen auf Deutsch und Englisch; Beschriftung „Objekt wählen“.", "Interface and messages in German and English; label “Choose object”."),
        ('', 'GEÄND · 09', 'CHG · 09', "Open Source unter AGPL-3.0.", "Open source under AGPL-3.0."),
    ]
    items = [
        ('', 'KAP · 01–08', 'CH · 01–08', "Erste Ausgabe des Anwenderhandbuchs: Bedienung, Fangpunkte, Licht und Export, eigene Objekte öffnen, Grenzen, Kurzreferenz.",
         "First edition of the user manual: operation, hotspots, light and export, opening your own objects, limits, quick reference."),
    ]
    out.append(page(lang, '10', f'''
    <h2 class="chapter">{L("Versionshistorie und Support", "Version history and support")}</h2>
    <div class="log">
      <div class="log__ver">
        <div><h4>{VERSION}</h4><time>{DATE}</time><span class="new">{L("AKTUELL", "CURRENT")}</span></div>
        <div class="log__items">{''.join(row(*it) for it in items_059)}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.5.8</h4><time>18.12.2026</time></div>
        <div class="log__items">{''.join(row(*it) for it in items_058)}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.5.6</h4><time>19.10.2026</time></div>
        <div class="log__items">{''.join(row(*it) for it in items_056)}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.5.5</h4><time>19.10.2026</time></div>
        <div class="log__items">{''.join(row(*it) for it in items_055)}</div>
      </div>
      <div class="log__ver">
        <div><h4>0.4.0</h4><time>10.10.2026</time></div>
        <div class="log__items">{''.join(row(*it) for it in items)}</div>
      </div>
    </div>
    <div class="section section--soft"><div class="duo">
      <div><div class="section__label">SUPPORT</div><p>{L("Per E-Mail an viewer@suehlo.de. Bei Fragen zu einem Objekt hilft der Link aus „Export“.", "By e-mail to viewer@suehlo.de. For questions about an object, the link from “Export” helps.")}</p></div>
      <div><div class="section__label">{L("DIESES HANDBUCH", "THIS MANUAL")}</div><p>{L(f"Deutsche Fassung {VERSION}, Stand {DATE}. Die englische Fassung erscheint als eigenes Dokument <span class=\"mono\">GDL-Viewer_User_Manual_EN</span>. Einrichtung und Betrieb: Handbuch für Entwickler und Betreiber.", f"English version {VERSION}, as of {DATE}. The German version is a separate document <span class=\"mono\">GDL-Viewer_Anwender_Handbuch_DE</span>. Set-up and operation: manual for developers and operators.")}</p></div>
    </div></div>
''', L("Versionshistorie · GDL Viewer", "Version history · GDL Viewer")))

    out[1] = out[1].replace('__TOC_ROWS__', hb.toc_rows(lang, out))
    title = f'{OBJ} {VERSION} — {L("Anwenderhandbuch", "User manual")}'
    head = re.sub(r'<title>.*?</title>', f'<title>{title}</title>', hb.HEAD).replace('<html lang="de">', f'<html lang="{lang}">')
    return head + '<body>\n\n' + '\n'.join(out) + '\n</body>\n</html>\n'


if __name__ == '__main__':
    for lang, name in (('de', 'GDL-Viewer_Anwender_Handbuch_DE.html'), ('en', 'GDL-Viewer_User_Manual_EN.html')):
        (HERE / name).write_text(build(lang), encoding='utf-8')
        print('→', name)
