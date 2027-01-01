# GDL Viewer (VS Code)

Live preview of the GDL object beside the editor — 3D, floor plan and settings dialog from the GDL Viewer,
calculated straight from the sources (`02_source` or HSF folders from libpart2hsf), without compiling.

*Deutsche Fassung weiter unten.*

## Use

- **Open:** eye icon at the top right of the editor of a `.gdl` file, `GDL-Vorschau` in the status bar
  or `⇧⌘P` → **GDL Viewer: Open preview**. Starts the local preview server if it is not running.
- **Follows the editor:** switch to a file of another object and the preview shows that object.
  Macros of the same project keep the shown object (it calls them).
- **Saving** calculates again; the values you set are kept.
- **Click to the source:** a click (not a drag) on a body in 3D opens the script that made it, at that line —
  also in a macro. Only files below `gdlViewer.sourceRoot`; the wall of the preview has no source.
- **Hide the settings:** button "Einstellungen" in the header of the preview — more room for 3D and floor plan.
  The choice also applies to the next objects.

## Messages in the editor

| The viewer reports | shown as |
|---|---|
| Error in the script (also in a macro) | red squiggle at the line, Problems panel |
| Unknown command, please add it | yellow squiggle at its first use |
| Interpreter warnings | information (blue) — often caused by the missing Archicad environment |
| `PRINT` | output window "GDL Viewer" |

The messages come from the viewer's interpreter, not from Archicad. **GDL Syntax-Check** stays responsible for
checking the compiler; both appear separately in the Problems panel (source "GDL Viewer").

## Settings

| Setting | Default |
|---|---|
| `gdlViewer.serverScript` | empty: the bundled server |
| `gdlViewer.sourceRoot` | empty — shared folders, one or a list (`["~/GDL", "~/GDL-HSF"]`); only objects below them. If an object lies outside, a click on "Ordner … freigeben" shares its folder |
| `gdlViewer.port` | `8090` |
| `gdlViewer.followEditor` | on |
| `gdlViewer.autoOpen` | off |

**GDL Viewer: Stop preview server** stops a server started by VS Code. A server started otherwise
(e.g. `server/bin/dev-viewer.sh` in a terminal) keeps running and is shared.

## Licence

GNU Affero General Public License 3.0 (`LICENSE`, SPDX `AGPL-3.0-only`). Third-party components and details:
`NOTICE.md`. **GDL Viewer: Licences and Graphisoft permissions** (`⇧⌘P`) opens these files.

Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft
Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the
distributor. Graphisoft does not endorse this product. The permissions are included as
`GRAPHISOFT-PUBLIC-PERMISSIONS.pdf` (open it with the command above).

GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE.
Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE.

## Building

```bash
npm install
npm run build && npm test
./build-standalone.sh   # one package per platform in release/
```

---

# GDL Viewer (VS Code) — Deutsch

Live-Vorschau des GDL-Objekts neben dem Editor — 3D, Grundriss und Einstellungsdialog aus dem
GDL Viewer, gerechnet direkt aus den Quellen (`02_source` oder HSF-Ordner aus libpart2hsf), ohne Kompilieren.

## Bedienung

- **Öffnen:** Auge-Symbol oben rechts im Editor einer `.gdl`-Datei, `GDL-Vorschau` in der Statusleiste
  oder `⇧⌘P` → **GDL Viewer: Vorschau öffnen**. Startet den lokalen Vorschau-Server, falls er nicht läuft.
- **Folgt dem Editor:** Wechselst du zu einer Datei eines anderen Objekts, zeigt die Vorschau dieses Objekt.
  Makros desselben Projekts lassen das angezeigte Objekt stehen (es ruft sie ja auf).
- **Speichern** rechnet neu; eingestellte Werte bleiben.
- **Klick zur Quelle:** Ein Klick (nicht Ziehen) auf einen Körper im 3D öffnet das Skript, das ihn erzeugt hat,
  an dieser Zeile — auch in einem Makro. Nur Dateien unter `gdlViewer.sourceRoot`; die Wand der Vorschau hat keine Quelle.
- **Einstellungen ausblenden:** Knopf „Einstellungen“ in der Kopfzeile der Vorschau — mehr Platz für 3D und
  Grundriss. Die Wahl gilt auch für die nächsten Objekte.

## Meldungen im Editor

| Viewer meldet | erscheint als |
|---|---|
| Fehler im Skript (auch im Makro) | rote Wellenlinie in der Zeile, Problems-Panel |
| Befehl unbekannt, bitte nachpflegen | gelbe Wellenlinie beim ersten Vorkommen |
| Warnungen des Interpreters | Information (blau) — oft Folge der fehlenden Archicad-Umgebung |
| `PRINT` | Ausgabefenster „GDL Viewer“ |

Quelle der Meldungen ist der Interpreter des Viewers, nicht Archicad. Für die Compilerprüfung bleibt
**GDL Syntax-Check** zuständig; beide stehen getrennt im Problems-Panel (Quelle „GDL Viewer“).

## Einstellungen

| Einstellung | Vorgabe |
|---|---|
| `gdlViewer.serverScript` | leer: der mitgelieferte Server |
| `gdlViewer.sourceRoot` | leer — freigegebene Ordner, einer oder eine Liste (`["~/GDL", "~/GDL-HSF"]`); nur Objekte darunter. Liegt ein Objekt außerhalb, gibt ein Klick auf „Ordner … freigeben“ seinen Ordner frei |
| `gdlViewer.port` | `8090` |
| `gdlViewer.followEditor` | an |
| `gdlViewer.autoOpen` | aus |

**GDL Viewer: Vorschau-Server beenden** beendet einen von VS Code gestarteten Server. Ein anders gestarteter
Server (z. B. `server/bin/dev-viewer.sh` im Terminal) läuft weiter und wird mitbenutzt.

## Lizenz

GNU Affero General Public License 3.0 (`LICENSE`, SPDX `AGPL-3.0-only`). Fremdbestandteile und Einzelheiten:
`NOTICE.md`. **GDL Viewer: Lizenzen und Graphisoft-Erlaubnis** (`⇧⌘P`) öffnet diese Dateien.

„Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft
Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the
distributor. Graphisoft does not endorse this product.“ Die Erlaubnis liegt als
`GRAPHISOFT-PUBLIC-PERMISSIONS.pdf` bei (zu öffnen mit dem Befehl oben).

GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder
unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE.
