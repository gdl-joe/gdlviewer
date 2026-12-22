# GDL Viewer

Copyright © 2026 Joachim Sühlo

Dieses Programm ist freie Software: Sie können es unter den Bedingungen der **GNU Affero General Public License,
Version 3** (AGPL-3.0, Datei [`LICENSE`](LICENSE)) weitergeben und verändern. Wer eine veränderte Fassung weitergibt oder als
Dienst im Netz betreibt, muss deren Quelltext unter derselben Lizenz zugänglich machen. Beiträge sind willkommen.

This program is free software under the **GNU Affero General Public License, version 3** (file [`LICENSE`](LICENSE)).
Anyone who distributes a modified version, or runs one as a network service, must make its source available
under the same license. Contributions are welcome.

## Name und Logo / Name and logo

Der Name „GDL Viewer“ und das Programmsymbol sind **nicht** Teil der Lizenz. Abgeleitete Fassungen bitte unter einem eigenen Namen und mit eigenem Symbol veröffentlichen und darin
angeben, wer sie weitergibt.

The name "GDL Viewer" and the program icon are **not** covered by the license. Please publish derived versions under a name and icon of your own and state who distributes them.

## Verwendete Komponenten / Third-party components

| Komponente | Lizenz |
|---|---|
| PHP 8.4 (statisch gebaut mit static-php-cli) — Desktop-App, VS-Code-Erweiterung | PHP License 3.01 (`LICENSE-PHP.txt`); static-php-cli: MIT |
| Electron, Chromium — Desktop-App | MIT; Chromium: BSD und weitere (`LICENSES.chromium.html` im Programm) |
| three.js, three-bvh-csg, jsPDF, svg2pdf.js, html2canvas, DOMPurify | MIT bzw. MIT/Apache-2.0 |
| IBM Plex Sans / Mono (Schriften der Oberfläche) | SIL Open Font License 1.1 |
| Archicad-27-Standardattribute und Texturen (`server/resources/attributes-ac27.json`, `server/public/textures/`) | Graphisoft SE, Graphisoft Public Permissions (siehe unten) |
| Neutrale Attributtabelle (`server/resources/attributes-neutral.json`) | berechnet von `server/bin/make-neutral-attributes.php`, keine Daten aus Archicad; Teil dieses Programms; Rückfall, wenn die Archicad-Tabelle fehlt |

## Graphisoft-Attribute und Texturen / Graphisoft attributes and textures

Contains standard attribute data and/or library textures provided by Graphisoft SE. Used under the Graphisoft
Public Permissions accompanying this distribution. Modifications, where applicable, have been made by the
distributor. Graphisoft does not endorse this product.

Die Graphisoft Public Permissions (Schedule 1 der unterzeichneten Vereinbarung zwischen der Graphisoft SE und dem
Entwickler) liegen als [`GRAPHISOFT-PUBLIC-PERMISSIONS.pdf`](GRAPHISOFT-PUBLIC-PERMISSIONS.pdf) bei. / The Graphisoft Public Permissions (Schedule 1 of
the signed agreement between Graphisoft SE and the developer) accompany this distribution as
[`GRAPHISOFT-PUBLIC-PERMISSIONS.pdf`](GRAPHISOFT-PUBLIC-PERMISSIONS.pdf).

Betroffen sind / Covered files:

- `server/resources/attributes-ac27.json` — Standardattribute von Archicad 27 (Materialien, Baustoffe, Stiftsätze,
  Schraffuren, Linientypen, Profile) / Archicad 27 standard attributes (surfaces, building materials, pen tables,
  fills, line types, profiles)
- `server/public/textures/*.jpg` — die Texturbilder dieser Materialien / the texture images of these surfaces

Änderungen durch den Weitergebenden / Modifications made by the distributor:

- Die Attribute wurden aus dem XML-Attributexport von Archicad in das JSON-Format des Viewers übertragen
  (`server/bin/import-attributes.php`). / The attributes were converted from Archicad's XML attribute export into
  the viewer's JSON format (`server/bin/import-attributes.php`).
- Die Texturbilder wurden ins JPEG-Format umgewandelt (Qualität 82), auf höchstens 512 Pixel verkleinert und
  umbenannt (Dateiname aus dem Texturnamen berechnet; `server/bin/import-textures.php`). / The texture images
  were converted to JPEG (quality 82), scaled down to at most 512 pixels and renamed (file name calculated from
  the texture name; `server/bin/import-textures.php`).

Diese Erlaubnis ist von der AGPL-3.0 dieses Programms getrennt; die Graphisoft-Inhalte stehen nicht unter der
AGPL. / These permissions are separate from the AGPL-3.0 of this program; the Graphisoft materials are not
placed under the AGPL.

## Demo-Objekt / Demo object

Das Demo-Objekt „Lueftung-ueber-Dach“ gehört nicht zum Programm. Es ist laut seiner Info-Seite „Open Source
(Attribution 4.0)“, programmiert von Joachim Sühlo. / The demo object "Lueftung-ueber-Dach" is not part of the
program. According to its info page it is "Open Source (Attribution 4.0)", written by Joachim Sühlo.

GDL Viewer ist ein unabhängiges Projekt. Es wird nicht von der Graphisoft SE entwickelt, zertifiziert oder unterstützt. Graphisoft, Archicad und GDL sind Marken oder eingetragene Marken der Graphisoft SE.

GDL Viewer is an independent project. It is not developed, certified or supported by Graphisoft SE. Graphisoft, Archicad and GDL are trademarks or registered trademarks of Graphisoft SE.
