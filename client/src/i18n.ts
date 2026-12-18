// Languages of the interface: German (the source texts) and English. The language comes from ?lang=de|en (links,
// embedding, the desktop app), else the last choice (Settings → Sprache/Language), else the browser: German for
// "de…", English otherwise. Texts are looked up by their German wording; {name} are placeholders.
// Static texts of the HTML pages are translated once at start (translateDom), texts made in code go through t().
// The interpreter's messages are translated by the server (api.php ?lang=en, I18n\Messages).

export type Lang = 'de' | 'en';

const KEY = 'gdlweb.lang';

function detect(): Lang {
  const q = new URLSearchParams(location.search).get('lang');
  if (q === 'de' || q === 'en') {
    try { localStorage.setItem(KEY, q); } catch { /* storage blocked */ }
    return q;
  }
  try {
    const stored = localStorage.getItem(KEY);
    if (stored === 'de' || stored === 'en') return stored;
  } catch { /* storage blocked */ }
  // automated browsers (preview pictures, GDL probe, interface test) read German status texts: German unless ?lang=
  if (navigator.webdriver) return 'de';
  return detectFromBrowser();
}

export const lang: Lang = detect();
document.documentElement.lang = lang;

/** Locale for numbers, dates and times. */
export const locale = lang === 'de' ? 'de-DE' : 'en-GB';

/** Remember a language and show the page in it. */
export function setLang(l: Lang): void {
  try { localStorage.setItem(KEY, l); } catch { /* storage blocked */ }
  const url = new URL(location.href);
  url.searchParams.delete('lang');
  if (l !== detectFromBrowser()) url.searchParams.set('lang', l);
  location.href = url.href;
}

function detectFromBrowser(): Lang {
  return (navigator.language || 'en').toLowerCase().startsWith('de') ? 'de' : 'en';
}

/** Text in the interface language; {name} replaced by vars. */
export function t(de: string, vars?: Record<string, string | number>): string {
  let s = lang === 'en' ? (EN[de] ?? de) : de;
  if (vars) for (const [k, v] of Object.entries(vars)) s = s.split(`{${k}}`).join(String(v));
  return s;
}

/** Static texts of a page: text nodes and the attributes title, placeholder, aria-label, alt (exact German wording). */
export function translateDom(root: ParentNode = document.body): void {
  if (lang === 'de') return;
  const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  for (let n = walk.nextNode(); n; n = walk.nextNode()) {
    const raw = n.nodeValue ?? '';
    const key = raw.replace(/\s+/g, ' ').trim();
    const en = key && EN[key];
    if (en) n.nodeValue = raw.replace(raw.trim(), en);
  }
  root.querySelectorAll?.('[title],[placeholder],[aria-label],[alt]').forEach(el => {
    for (const a of ['title', 'placeholder', 'aria-label', 'alt']) {
      const v = el.getAttribute(a);
      const en = v && EN[v.replace(/\s+/g, ' ').trim()];
      if (en) el.setAttribute(a, en);
    }
  });
  if (EN[document.title]) document.title = EN[document.title];
}

const EN: Record<string, string> = {
  // ---- viewer: rail, panel, toolbar
  'Bereiche': 'Sections',
  'Oberfläche': 'Interface',
  'Parameter': 'Parameters',
  'Hinweise': 'Messages',
  'Verlauf': 'History',
  'Info': 'Info',
  'Objektinfo': 'Object info',
  'Hell/Dunkel (T)': 'Light/dark (T)',
  'Tastaturkürzel (?)': 'Keyboard shortcuts (?)',
  'Anwenderhandbuch (PDF)': 'User manual (PDF)',
  'Einstellungen': 'Settings',
  'Kanten im 3D': 'Edges in 3D',
  'Sprache': 'Language',
  'Wählen …': 'Choose …',
  'Archicad verwenden': 'Use Archicad’s',
  'Gewählt': 'Chosen',
  'Aus Archicad': 'From Archicad',
  'Keiner gefunden – GSM, LCF und .libpack lassen sich nicht öffnen. Kostenlos bei Graphisoft: github.com/GRAPHISOFT/archicad-api-devkit (Releases)':
    'None found – GSM, LCF and .libpack cannot be opened. Free from Graphisoft: github.com/GRAPHISOFT/archicad-api-devkit (Releases)',
  'Objekt wählen': 'Choose object',
  'Objekt': 'Object',
  'Eigene GDL-Objekte ansehen: Ordner im 02_source- oder HSF-Format wählen': 'View your own GDL objects: choose a folder in 02_source or HSF format',
  'Öffnen': 'Open',
  'Panel ausblenden': 'Hide panel',
  'Panel einblenden': 'Show panel',
  'Interface-Skript': 'Interface script',
  'Seiten': 'Pages',
  'Alle Parameter auf Vorgabewerte setzen': 'Reset all parameters to their defaults',
  'Vorgabewerte': 'Defaults',
  '3D-Ansicht': '3D view',
  'Werkzeuge': 'Tools',
  'Rückgängig (Strg+Z)': 'Undo (Ctrl+Z)',
  'Wiederholen (Strg+Umschalt+Z)': 'Redo (Ctrl+Shift+Z)',
  'Ansicht': 'View',
  'Dialog ein/aus (0)': 'Dialog on/off (0)',
  'Dialog': 'Dialog',
  'Grundriss (2)': 'Floor plan (2)',
  'Grundriss': 'Floor plan',
  'Einstellungen ein- und ausblenden': 'Show or hide the settings',
  'Schnitt': 'Section',
  'Waagerecht': 'Horizontal',
  'Höhe': 'Height',
  'oberen Teil zeigen': 'show the upper part',
  'Senkrecht': 'Vertical',
  'Lage': 'Position',
  'Richtung': 'Direction',
  'andere Seite zeigen': 'show the other side',
  'Schnittebene im 3D am Pfeil ziehen': 'Drag the section plane by its arrow in 3D',
  'Schnitte aus': 'Sections off',
  'Lage in der Wand': 'Position in the wall',
  'Gespiegelt': 'Mirrored',
  'Gedreht (andere Wandseite)': 'Rotated (other side of the wall)',
  'Anschlagseite umgeschlagen': 'Reveal side flipped',
  'Höhe der Öffnung über dem Boden; die Wand steht immer auf dem Boden': 'Height of the opening above the floor; the wall always stands on the floor',
  'Brüstungshöhe': 'Sill height',
  'Anschlagtiefe': 'Reveal depth',
  'Abstand der Öffnung von der Wandfläche (Archicad: Anschlagtiefe der Öffnung); leer: Wert des Objekts (AC_wido_sill)': 'Distance of the opening from the wall face (Archicad: reveal depth of the opening); empty: the object\'s value (AC_wido_sill)',
  'Einpassen (F)': 'Fit (F)',
  'Einpassen': 'Fit',
  'Export': 'Export',
  'Bild (PNG)': 'Image (PNG)',
  'glTF (.gltf, Text)': 'glTF (.gltf, text)',
  'PDF (maßstäblich)': 'PDF (to scale)',
  'Konfiguration': 'Configuration',
  'Link kopieren': 'Copy link',
  'Anzeige': 'Display',
  'Wand (W)': 'Wall (W)',
  'Wand': 'Wall',
  'Hotspots (H) – im Grundriss und im 3D ziehen, um Parameter zu ändern': 'Hotspots (H) – drag them in the floor plan and in 3D to change parameters',
  'Bemaßung (M)': 'Dimensions (M)',
  'Bemaßung': 'Dimensions',
  'Licht (L: Schatten)': 'Light (L: shadows)',
  'Licht': 'Light',
  'Archicad (weich)': 'Archicad (soft)',
  'Sonne mit Schatten': 'Sun with shadows',
  'Schatten': 'Shadows',
  'Spiegelungen (Glas, Wasser, Metall, Lack)': 'Reflections (glass, water, metal, lacquer)',
  'Sonne': 'Sun',
  'Umgebung': 'Ambient',
  'Wandaufbau': 'Wall build-up',
  'Vergrößern': 'Zoom in',
  'Verkleinern': 'Zoom out',
  'Lade …': 'Loading …',
  'rechnet …': 'calculating …',
  'Tastaturkürzel ?': 'Keyboard shortcuts ?',
  'Tastaturkürzel': 'Keyboard shortcuts',
  'Schließen': 'Close',
  '3D · Grundriss': '3D · floor plan',
  'Wand ein/aus': 'Wall on/off',
  'Hotspots ein/aus': 'Hotspots on/off',
  'Bemaßung ein/aus': 'Dimensions on/off',
  'Schatten ein/aus': 'Shadows on/off',
  'Parameter suchen': 'Search parameters',
  'Rückgängig': 'Undo',
  'Strg Z': 'Ctrl Z',
  'Wiederholen': 'Redo',
  'Strg ⇧ Z': 'Ctrl ⇧ Z',
  'Hell / Dunkel': 'Light / dark',
  'Alles Weitere im': 'More in the',
  // ---- object choice
  'Objekt suchen …': 'Search object …',
  'Objekt suchen': 'Search object',
  'Liste': 'List',
  'Baum': 'Tree',
  'Ordner': 'Folder',
  'Alle Ordner': 'All folders',
  'Kein Objekt gefunden.': 'No object found.',
  'Hauptordner wählen ({key}O)': 'Choose main folder ({key}O)',
  'Ordner hier ablegen – er wird zum Hauptordner': 'Drop the folder here – it becomes the main folder',
  // ---- dialog page navigation
  'Seite wählen': 'Choose page',
  'Seite {id}': 'Page {id}',
  'Vorherige Seite': 'Previous page',
  'Nächste Seite': 'Next page',
  'Zurück zu „{title}“': 'Back to “{title}”',
  'Keine übergeordnete Seite': 'No parent page',
  // ---- parameter list
  'Länge': 'Length',
  'Winkel': 'Angle',
  'Zahl': 'Number',
  'Ja/Nein': 'Yes/no',
  'Text': 'Text',
  'Baustoff': 'Building material',
  'Stift': 'Pen',
  'Schraffur': 'Fill',
  'Linientyp': 'Line type',
  'Profil': 'Profile',
  'Parameter suchen …': 'Search parameters …',
  'Alle {n}': 'All {n}',
  'Geändert {n}': 'Changed {n}',
  'Vorgabewerte zeigen': 'Show defaults',
  'Alle zurücksetzen': 'Reset all',
  'Name': 'Name',
  'Beschreibung': 'Description',
  'Wert': 'Value',
  'Werteliste': 'Value list',
  'Auf Vorgabe zurücksetzen': 'Reset to default',
  'Vorgabe: {v}': 'Default: {v}',
  'Keine Parameter gefunden.': 'No parameters found.',
  'Ein': 'On',
  'Aus': 'Off',
  // ---- attribute pickers of the dialog
  'Oberflächen': 'Surfaces',
  'Oberfläche: {s}': 'Surface: {s}',
  'Baustoffe': 'Building materials',
  'Stifte': 'Pens',
  'Schraffuren': 'Fills',
  'Linientypen': 'Line types',
  'Profile': 'Profiles',
  // ---- main: dialog, status, hints, info, files, history
  'Dieses Objekt hat kein Interface-Skript.': 'This object has no interface script.',
  'Interface-Skript: {m}': 'Interface script: {m}',
  'Noch keine Änderungen.': 'No changes yet.',
  '{n} Änderungen': '{n} changes',
  '{n} Hinweise': '{n} messages',
  '{n} Parameter': '{n} parameters',
  '{w} Warnungen · {i} Infos': '{w} warnings · {i} info',
  '{names} – ziehen zum Ändern': '{names} – drag to change',
  '+{n} weitere': '+{n} more',
  'Darstellung unvollständig ({s}-Skript)': 'Display incomplete ({s} script)',
  'Live · {project} · gespeichert {time}': 'Live · {project} · saved {time}',
  'Fehler im {where}: {m}': 'Error in the {where}: {m}',
  '{s}-Skript': '{s} script',
  'Makro {name}, {s}-Skript': 'Macro {name}, {s} script',
  '{what} aus {script}, Zeile {line}': '{what} from {script}, line {line}',
  'Körper': 'Body',
  'Element': 'Element',
  '{s}-Skript, Zeile {line}': '{s} script, line {line}',
  '{n} Körper': '{n} bodies',
  '{n} geschnitten': '{n} cut',
  '({n} Schnitt-Fehler)': '({n} cut errors)',
  'Grundriss {n} Elemente': 'Floor plan {n} elements',
  ' + Projektion': ' + projection',
  'Server {a} ms · 3D {b} ms · Aufbau {c} ms': 'Server {a} ms · 3D {b} ms · build {c} ms',
  'Befehl unbekannt, bitte nachpflegen: {list}': 'Unknown command, please report: {list}',
  'Befehl unbekannt, bitte nachpflegen: {cmd} ({view}, {n}×)': 'Unknown command, please report: {cmd} ({view}, {n}×)',
  'Verbindung fehlgeschlagen: {e}': 'Connection failed: {e}',
  'Live-Vorschau: kein Objekt gefunden – liegt es in einem Quellordner des Vorschau-Servers?': 'Live preview: no object found – is it inside a source folder of the preview server?',
  'Objekt „{name}“ ist nicht verfügbar.': 'Object “{name}” is not available.',
  'Keine Objekte – {p}': 'No objects – {p}',
  'Noch keine Objekte – die Sammlungen werden eingelesen …': 'No objects yet – the collections are being read …',
  'Keine Objekte im Hauptordner – Datei → Hauptordner wählen': 'No objects in the main folder – File → Choose main folder …',
  'Keine Objekte – Sammlungen als Ordner in bibliothek/ ablegen oder Quellen in config.json eintragen (Handbuch Kapitel 03 und 08)': 'No objects – put collections as folders into bibliothek/ or enter sources in config.json (manual chapters 03 and 08)',
  'Fehler': 'Error',
  'Warnung': 'Warning',
  'Master': 'Master',
  'Interface': 'Interface',
  'Eigenschaften': 'Properties',
  'Kontext': 'Context',
  'Warnungen {n}': 'Warnings {n}',
  'Infos {n}': 'Info {n}',
  'Letzter Aufbau {time}': 'Last build {time}',
  'Zeile {n}': 'Line {n}',
  'Keine Hinweise.': 'No messages.',
  'Bibliothek': 'Library',
  'Subtyp': 'Subtype',
  'Archicad': 'Archicad',
  'gerechnet wie Archicad 27': 'calculated like Archicad 27',
  'Rechtliches': 'Legal',
  'GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE.': 'GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE. Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE.',
  'Lizenztexte: Befehl „GDL Viewer: Lizenzen und Graphisoft-Erlaubnis“ in der Befehlspalette.': 'Licence texts: command “GDL Viewer: Licences and Graphisoft permissions” in the command palette.',
  'Hinweise und Änderungen (NOTICE)': 'Notices and modifications (NOTICE)',
  'Lizenz GNU AGPL-3.0': 'Licence GNU AGPL-3.0',
  'Quelltext': 'Source code',
  'Skripte': 'Scripts',
  'Vom Objekt geschriebene Dateien': 'Files written by the object',
  'Das Objekt hat {what} über das Text-Add-on erzeugt. Sie werden nur gespeichert, wenn Sie sie hier herunterladen.': 'The object created {what} with the text add-on. They are kept only if you download them here.',
  'eine Datei': 'one file',
  '{n} Dateien': '{n} files',
  ', gekürzt': ', truncated',
  'Herunterladen': 'Download',
  'Dateien ({n}) zum Herunterladen unter Info': 'Files ({n}) to download under Info',
  'Im gewählten Ordner sind keine GDL-Quellen (1-Master-Script.gdl … oder HSF scripts/ + paramlist.xml).': 'The chosen folder holds no GDL sources (1-Master-Script.gdl … or HSF scripts/ + paramlist.xml).',
  'Der Ordner ist zu groß (höchstens 10 MB und 600 Dateien).': 'The folder is too large (at most 10 MB and 600 files).',
  '{n} Objekt(e) aus dem Ordner geladen – die Dateien liegen eine Stunde auf dem Server und werden dann gelöscht.': '{n} object(s) loaded from the folder – the files stay on the server for one hour and are deleted then.',
  'Ordner konnte nicht geladen werden: {e}': 'The folder could not be loaded: {e}',
  'Link zur Konfiguration kopiert ({n} geänderte Parameter)': 'Link to the configuration copied ({n} changed parameters)',
  'Link zur Konfiguration:': 'Link to the configuration:',
  'Export fehlgeschlagen: {e}': 'Export failed: {e}',
  'Sammlungen werden eingelesen … {n} von {total} · {title}': 'Reading collections … {n} of {total} · {title}',
  'Server antwortet mit {status}': 'Server answers with {status}',
  // ---- export
  'Kein 3D-Modell vorhanden': 'No 3D model',
  'Kein Grundriss vorhanden': 'No floor plan',
  'Grundriss passt auch 1:500 nicht auf A1': 'The floor plan does not fit on A1 even at 1:500',
  'Grundriss  ·  Maßstab 1:{scale}  ·  {sheet}': 'Floor plan  ·  scale 1:{scale}  ·  {sheet}',
  'Bild konnte nicht erzeugt werden': 'The image could not be made',
  // ---- admin page
  'GDL Web Viewer – Verwaltung': 'GDL Web Viewer – Administration',
  'GDL Web Viewer · Verwaltung': 'GDL Web Viewer · Administration',
  'Zum Viewer': 'To the viewer',
  'Abmelden': 'Log out',
  'Anmelden': 'Log in',
  'Verwaltung der Objektsammlungen dieses Viewers.': 'Administration of this viewer’s object collections.',
  'Passwort': 'Password',
  'Sammlungen': 'Collections',
  'Jede Sammlung ist ein Ordner unter': 'Each collection is a folder below',
  'auf dem Server. Sichtbare Sammlungen erscheinen in der Ordnerwahl des Viewers; ausgeblendete nur über einen Link oder als einzelnes Objekt. Hochladen: Quellordner (02_source), HSF oder Library-XML – auch als ZIP. GSM-Dateien gehen nicht (auf dem Server gibt es keinen Konverter).': 'on the server. Visible collections appear in the folder choice of the viewer, hidden ones only through a link or as a single object. Upload: source folders (02_source), HSF or library-part XML – also as ZIP. GSM files are not possible (there is no converter on the server).',
  'Die Sammlungen sind die Unterordner Deines Hauptordners. Ordner und Dateien änderst Du im Finder bzw. Explorer; hier legst Du Namen und Sichtbarkeit fest.': 'The collections are the subfolders of your main folder. Change folders and files in Finder or Explorer; here you set names and visibility.',
  'Name der neuen Sammlung': 'Name of the new collection',
  'Sammlung anlegen': 'Create collection',
  'Links und Einbettung': 'Links and embedding',
  'Direktlink oder iframe-Code für eine oder mehrere Sammlungen oder für ein einzelnes Objekt.': 'Direct link or iframe code for one or more collections or a single object.',
  'Was': 'What',
  'Ein Objekt': 'One object',
  'Vorgabe (allein: voll, eingebettet: kompakt)': 'Default (alone: full, embedded: compact)',
  'voll – alle Werkzeuge': 'full – all tools',
  'Kompakt – Bereiche, ohne Entwicklerwerkzeuge': 'compact – sections, without developer tools',
  'schlicht – Reiter, für Dokumentationsseiten': 'plain – tabs, for documentation pages',
  'Direktlink': 'Direct link',
  'Kopieren': 'Copy',
  'Kopiert': 'Copied',
  'iframe-Code': 'iframe code',
  'Verwaltung nicht verfügbar': 'Administration not available',
  'Noch keine Sammlung.': 'No collection yet.',
  'Name der Sammlung': 'Name of the collection',
  '{n} Objekt': '{n} object',
  '{n} Objekte': '{n} objects',
  'Ordner auf dem Server': 'Folder on the server',
  'aus dem Programmpaket': 'from the program package',
  'Inhalt liegt in bibliothek/ und wird hier verwaltet': 'Content lies in bibliothek/ and is managed here',
  'Kommt mit jedem Programm-Update; hier nur ein-/ausblenden': 'Comes with every program update; only show/hide here',
  'für Besucher sichtbar': 'visible for visitors',
  'Ordner hochladen …': 'Upload folder …',
  'ZIP/Dateien hochladen …': 'Upload ZIP/files …',
  'Objekte ({n})': 'Objects ({n})',
  'Neu einlesen': 'Read again',
  'Sammlung löschen': 'Delete collection',
  'Link': 'Link',
  'Löschen': 'Delete',
  'Keine Objekte.': 'No objects.',
  '„{title}“ gespeichert.': '“{title}” saved.',
  'Sammlung „{title}“ mit ihrem Ordner und allen {n} Objekten löschen? Das lässt sich nicht rückgängig machen.': 'Delete the collection “{title}” with its folder and all {n} objects? This cannot be undone.',
  '„{title}“ gelöscht.': '“{title}” deleted.',
  'Objekt „{name}“ aus „{title}“ löschen (seine Quelldateien auf dem Server)?': 'Delete the object “{name}” from “{title}” (its source files on the server)?',
  'Eingelesen: {text}': 'Read: {text}',
  'Sammlung „{title}“ angelegt – jetzt Objekte hochladen.': 'Collection “{title}” created – now upload objects.',
  'Keine passenden Dateien (Quellen .gdl/.xml, Bilder, ZIP).': 'No suitable files (sources .gdl/.xml, images, ZIP).',
  'Hochladen … {p} %': 'Uploading … {p} %',
  '{n} Datei(en) hochgeladen': '{n} file(s) uploaded',
  ', {n} übergangen ({list})': ', {n} skipped ({list})',
  '. Eingelesen: {r}': '. Read: {r}',
  'Hochladen fehlgeschlagen: {e}': 'Upload failed: {e}',
  'Einbetten erlaubt auf: {sites} – weitere Seiten in config.json „embed“ eintragen.': 'Embedding allowed on: {sites} – add further sites to config.json “embed”.',
  'Einbetten ist auf diesem Server nur auf der eigenen Seite erlaubt – fremde Seiten in config.json „embed“ eintragen.': 'On this server embedding is allowed on its own site only – add other sites to config.json “embed”.',
  ' (ausgeblendet)': ' (hidden)',
  // sync statuses of the server (admin page)
  'aktualisiert': 'updated',
  'unverändert': 'unchanged',
  'fehler': 'error',
  'fehlt': 'missing',
  'leer': 'empty',
};
