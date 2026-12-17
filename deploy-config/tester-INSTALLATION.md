# GDL Web Viewer für den eigenen Webserver

Der GDL Web Viewer zeigt Archicad-Objekte im Browser: 3D, Grundriss und den Einstellungsdialog wie in Archicad.
Der Server rechnet die GDL-Skripte selbst; die Quelltexte verlassen den Server nie.

Dieses Paket enthält **keine Objekte** und **keine Attribute aus Archicad**. Sie legen Ihre eigenen Objekte in den
Ordner `bibliothek/` (siehe unten).

Rückmeldungen, Fehler und Wünsche bitte an **gdl@suehlo.de**.

## Voraussetzungen

- Webspace mit **Apache 2.4** und **PHP 8.3, 8.4 oder 8.5**, `.htaccess` erlaubt (z. B. all-inkl, Strato, IONOS)
- eine eigene (Sub-)Domain mit **HTTPS**, deren Dokumentenstamm Sie selbst festlegen können
- PHP-Erweiterungen: `json`, `simplexml`, `mbstring` (bei den üblichen Anbietern vorhanden); `zip` nur für das
  Hochladen von ZIP-Dateien über die Verwaltungsseite

## Installation

1. ZIP entpacken. Der Ordner enthält `public/`, `src/`, `resources/`, `vendor/`, `storage/`, `bibliothek/`, `bin/`
   und `config.json`.
2. Den **ganzen Ordner** per FTP auf den Webspace laden, z. B. nach `/gdl-viewer/`.
   **Wichtig:** Auch die versteckten Dateien `.htaccess` mit hochladen (in `public/`, `src/`, `resources/`,
   `vendor/`, `storage/`, `bibliothek/`, `bin/`). Sie verhindern, dass Programmcode und Objekte von außen
   abrufbar sind. Im FTP-Programm ggf. „versteckte Dateien anzeigen“ einschalten.
3. Den **Dokumentenstamm** der (Sub-)Domain auf den Unterordner **`public/`** setzen, z. B. `/gdl-viewer/public/`.
   Nur dieser Ordner darf aus dem Internet erreichbar sein.
4. Die Adresse im Browser öffnen. Ohne Objekte zeigt der Viewer einen Hinweis — das ist richtig so.
5. Prüfen: `https://<ihre-domain>/api.php?action=health` antwortet mit der Version.
   `https://<ihre-domain>/../config.json` und `https://<ihre-domain>/src/` dürfen **nicht** erreichbar sein.

Der Ordner `storage/` muss für PHP beschreibbar sein (der Server legt dort die eingelesenen Objekte und einen
Zwischenspeicher ab). Bei den üblichen Anbietern ist das ohne weiteres der Fall.

## Eigene Objekte

Jeder Unterordner von `bibliothek/` ist eine **Sammlung** und erscheint in der Objektauswahl:

```
bibliothek/
  meine-tueren/          ← Sammlung „meine-tueren“
    Tür 1/               ← ein Objekt als Quellordner …
    Tür 2/
    ordner.json          ← optional: Name und Sichtbarkeit
```

Möglich sind diese Formen (auch gemischt, gern mit Unterordnern):

| Form | Erkennbar an |
|---|---|
| Quellordner | `1-Master-Script.gdl` … `8-Backward-Script.gdl` und `Parameters.xml` |
| HSF | `libpartdata.xml`, `paramlist.xml`, Ordner `scripts/` |
| Library-XML | eine `.xml`-Datei mit `<Symbol>` |

**Nicht möglich** sind `.gsm`, `.lcf` und `.libpack` — auf dem Webserver gibt es keinen Konverter von Graphisoft.
GSM vorher umwandeln: mit dem LP_XMLConverter (`LP_XMLConverter libpart2hsf objekt.gsm zielordner`, liegt im
Archicad-Programmordner) — oder die Desktop-App „GDL Viewer“ verwenden, die das selbst erledigt.
Ordner nicht als ZIP hochladen, sondern entpackt.

Neue oder geänderte Ordner liest der Server beim nächsten Aufruf des Viewers ein — er prüft höchstens einmal pro
Minute. Erscheint eine Sammlung nicht gleich, nach einer Minute die Seite neu laden.
Makros werden über ihren Namen gefunden — zuerst in derselben Sammlung, dann in allen anderen.

`ordner.json` (optional):

```json
{ "title": "Meine Türen", "visible": true, "openSource": true }
```

- `title` — Name in der Objektauswahl
- `visible: false` — Sammlung erscheint nicht in der Auswahl, ist aber per Link `?ordner=meine-tueren` erreichbar
- `openSource: true` — Meldungen nennen Skript und Zeile (nur für eigene, öffentliche Objekte)

## Verwaltungsseite (optional)

Mit Passwort lassen sich Sammlungen auch im Browser anlegen, hochladen, ein- und ausblenden, und die Seite
erzeugt Links und iframe-Code.

1. Auf einem Rechner mit PHP: `php bin/admin-password.php` — Passwort zweimal eingeben (mindestens 10 Zeichen).
2. Die ausgegebene Zeile in `config.json` eintragen, z. B.:
   ```json
   { "upload": false, "autoSync": 0, "sources": [], "embed": [], "admin": { "password": "$2y$10$…" } }
   ```
3. `https://<ihre-domain>/admin.html` aufrufen. Ohne Passwort bleibt die Verwaltung ausgeschaltet.

## Auf anderen Seiten einbetten

Ohne weitere Einstellung darf der Viewer nur auf seiner eigenen Domain gezeigt werden. Für andere Seiten:

1. In `config.json` unter `"embed"` eintragen, z. B. `["https://example.com", "https://*.example.com"]`.
2. In `public/.htaccess` in der Zeile `Content-Security-Policy` hinter `frame-ancestors 'self'` dieselben
   Adressen ergänzen, z. B. `frame-ancestors 'self' https://example.com https://*.example.com`.

Beispiel für den iframe-Code:

```html
<iframe src="https://<ihre-domain>/?embed=1&gsm=Objektname" width="100%" height="640" style="border:0"
        allow="fullscreen" loading="lazy" title="GDL Web Viewer"></iframe>
```

Weitere Adressen (`?ordner=`, `?ui=schlicht`, `?lang=en` …) beschreibt das Handbuch, Kapitel 07.

## Bekannte Grenzen

- Materialien, Stifte, Schraffuren, Linientypen und Profile sind die **Standardattribute von Archicad 27** mit ihren
  Texturen, mit Erlaubnis von Graphisoft (Vermerk und Einzelheiten in `NOTICE.md`). Wer eigene Attribute braucht:
  in Archicad über den Attributmanager als XML exportieren, dann auf einem Rechner mit PHP
  `php bin/import-attributes.php <export.xml> ac27-standard "<Stiftsatz>"`; die entstandene Datei liegt in
  `storage/attributes/`, muss mit auf den Server und hat Vorrang vor der mitgelieferten Tabelle.
- Befehle, die der Viewer noch nicht kennt, nennt die Statusleiste („Befehl unbekannt“) — eine Rückmeldung
  mit dem Objekt hilft beim Nachpflegen.

## Handbücher und Lizenz

- `handbuch/` — Anwenderhandbuch und Handbuch für Entwickler und Betreiber, jeweils Deutsch und Englisch
- `LICENSE` — GNU Affero General Public License 3.0 (AGPL-3.0); `NOTICE.md` — Name, Logo, Fremdbestandteile
