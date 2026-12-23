# GDL Viewer

![GDL Viewer: settings dialog of a roof vent pipe on the left, its 3D model on the right](04_documentation/Handbuch/assets/gdl-viewer.png)

GDL Viewer shows Archicad library parts outside Archicad — 3D model, floor plan and the settings dialog, as
Archicad shows them. It brings its own GDL interpreter (PHP): the parameter, master, 2D, 3D and interface scripts
of an object run on the server, the browser shows the result (three.js). Behaviour is measured against
Archicad 27.

Three editions share the interpreter and the interface:

| Edition | Folder | What it is |
|---|---|---|
| Web viewer | `server/`, `client/` | PHP server + browser interface; embedded in web pages and GDL references — the GDL source never leaves the server |
| Desktop app „GDL Viewer“ | `desktop/` | Electron app for macOS and Windows with a static PHP; shows the libraries of a folder on your computer, also GSM, LCF and `.libpack` through Graphisoft's LP_XMLConverter |
| VS Code extension | `vscode-extension/` | live preview while writing GDL: every saved script is calculated at once, errors at the script line |

Status: preview (0.5.x). The manuals are in `04_documentation/Handbuch/` (German and English, PDF).
Downloads: see [Releases](../../releases).

## Requirements

| Edition | Runs on | Note |
|---|---|---|
| Desktop app | **macOS 13 (Ventura) or later**, Apple Silicon or Intel · **Windows 10/11, 64-bit** | macOS 12 (Monterey) and older are **not** supported: the app is built on Electron 44, which needs macOS 13 |
| VS Code extension | VS Code 1.85 or later on macOS (Apple Silicon or Intel) and Windows (64-bit) | the bundled PHP runs on macOS 12.0 or later — on macOS 12 it works as long as your VS Code still runs there |
| Web viewer | web server with Apache and PHP 8.3 to 8.5 | visitors: a current browser with WebGL |

Archicad is not needed for viewing. Reading GSM, LCF and `.libpack` needs Graphisoft's LP_XMLConverter: it comes
with every Archicad and is also free of charge at [GRAPHISOFT/archicad-api-devkit](https://github.com/GRAPHISOFT/archicad-api-devkit/releases) (Releases).
It is not included here, as its licence does not allow redistribution — download it yourself and choose it in the
desktop app under Settings → LP_XMLConverter.

## Repository layout

```
server/            GDL interpreter, API (public/api.php), importers, admin page backend, tests (PHPUnit)
  src/Gdl/         lexer, parser, interpreter, 2D/3D geometry, dialog (interface script)
  src/Storage/     object store, importers (source folders, HSF, library-part XML, GSM, LCF, .libpack)
  bin/             command-line tools (sync-sources, import-library, import-attributes, admin-password …)
  resources/       context of the simulated Archicad environment (wall, units, project, fonts)
client/            browser interface (TypeScript, Vite, three.js)
desktop/           Electron app (main.js, preload.js, build.sh)
vscode-extension/  VS Code extension (TypeScript)
deploy-config/     package scripts: web package, download package, offline package, app server; check-public.sh
04_documentation/  manuals (generated from build_handbuch.py / build_anwender.py)
```

## Getting started (own computer)

Requirements: PHP 8.3+, Composer, Node.js 20+.

```bash
cd server && composer install && composer test      # interpreter and API tests
cd client && npm install && npm run build           # interface → client/dist
cd server && composer serve                          # http://localhost:8080 (PHP built-in server)
```

For development of the interface: `composer serve` in `server/` and `npm run dev` in `client/`
(http://localhost:5173).

Objects: put collections as folders into `server/bibliothek/` (one subfolder per collection: source folders in the
02_source layout, HSF or library-part XML), or list source paths in `server/config.json`
(template: `server/config.example.json`). GSM, LCF and `.libpack` need Graphisoft's LP_XMLConverter (see
above; path in `config.json` → `"converter"`).

### Attribute table

Repository and all packages hold the Archicad 27 standard attributes (`server/resources/attributes-ac27.json`) and
their textures (`server/public/textures/`), used with Graphisoft's permission (see [`NOTICE.md`](NOTICE.md)). If that table is
missing, `server/resources/attributes-neutral.json` takes over, calculated by `server/bin/make-neutral-attributes.php`
without any data from Archicad. A table of your own in `server/storage/attributes/ac27-standard.json` wins over both:
export the attributes as XML with the Attribute Manager, then

```bash
cd server && php bin/import-attributes.php "<export.xml>" ac27-standard "<pen set>"
```


## Packages

```bash
deploy-config/build-viewer.sh                 # web package → deploy/<package>/ (document root: public/)
                                              # with the objects in server/storage/objects, e.g. a single demo object:
                                              # cd server && php bin/import-gsm.php <folder with the .gsm> --lib demo --title Demo --offen
deploy-config/build-viewer.sh --fuer-tester   # web package for download, no objects → deploy/GDL-Viewer-<v>-web.zip
desktop/build.sh mac | win                    # desktop app (static PHP from static-php-cli, downloaded once)
vscode-extension/build-standalone.sh          # VS Code extension, one VSIX per platform
```

Before every push and release: `deploy-config/check-public.sh` (also `check-public.sh <file.zip>`).

Signing and notarizing the macOS app needs your own Apple Developer ID (`desktop/build.sh mac --signiert`).

## Licence

GNU Affero General Public License 3.0 ([`LICENSE`](LICENSE), SPDX `AGPL-3.0-only`). The name „GDL Viewer“ and
the program icon are not covered by the licence — see [`NOTICE.md`](NOTICE.md), which
also lists the third-party components.

Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft
Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the
distributor. Graphisoft does not endorse this product. The files and the modifications are listed in [`NOTICE.md`](NOTICE.md),
the permissions themselves in [`GRAPHISOFT-PUBLIC-PERMISSIONS.pdf`](GRAPHISOFT-PUBLIC-PERMISSIONS.pdf).

GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE. Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE.

Contact: viewer@suehlo.de
