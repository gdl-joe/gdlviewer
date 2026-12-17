# GDL Web Viewer — Installation auf dem eigenen Rechner

Dieses Paket ist fertig gebaut. Sie brauchen nur **Herd** (oder MAMP) mit **PHP 8.3 oder neuer** —
kein Composer, kein Node.js, kein Internet.

## Voraussetzungen

- macOS 12 oder neuer (das verlangen Herd und das aktuelle MAMP); Windows ist noch nicht geprüft
- Herd (https://herd.laravel.com) mit PHP 8.3 oder neuer — oder MAMP mit PHP 8.3 oder neuer
- ein aktueller Browser mit WebGL

## In vier Schritten

1. **Entpacken** an einen festen Ort, z. B. `~/Programme/GDL-Web-Viewer`. Der Ordner bleibt dort liegen.
2. **Im Webserver anmelden**
   - Herd: Terminal öffnen, in den Ordner `server` wechseln und `herd link GDL_Web_Viewer` eingeben.
     Adresse: `http://GDL_Web_Viewer.test`
   - MAMP: Dokumentstamm auf den Ordner `server/public` setzen. Adresse: die von MAMP angezeigte.
3. **Quellen eintragen:** `server/config.example.json` kopieren als `server/config.json` und unter
   `sources` die Ordner mit Ihren Bibliotheken eintragen, z. B.
   ```json
   "sources": [
     { "path": "~/GDL/Meine-Bibliothek.project", "title": "Meine Bibliothek" },
     { "path": "~/GDL/HSF-Export", "title": "HSF-Export" }
   ],
   ```
   Ein Pfad kann ein Projektordner (`01_gsms` + `02_source`), ein Ordner mit solchen Projekten oder ein
   beliebiger Ordner mit Quellordnern, HSF, Library-XML oder GSM sein (GSM nur mit dem LP_XMLConverter,
   Eintrag `converter`).
4. **Browser öffnen** — die Bibliotheken erscheinen in der Objektauswahl. Gespeicherte Änderungen in den
   Quellen liest der Viewer nach wenigen Sekunden von selbst ein.

## Wenn etwas nicht erscheint

Die Statusleiste unten nennt die Ursache: eine fehlerhafte `config.json` (mit Zeile und Spalte) oder einen
Pfad, der nicht gefunden wurde. Im Terminal (Ordner `server`):

```
php bin/sync-sources.php --liste     welche Bibliotheken der Viewer aus den Einträgen bildet
php bin/sync-sources.php             sofort einlesen, mit Meldung je Bibliothek
```

## Handbücher

Im Ordner `handbuch/`: das Anwenderhandbuch (Bedienung) und das Handbuch für Entwickler und Betreiber
(Kapitel 03 Installation, Kapitel 08 Quellpfade). Das Anwenderhandbuch öffnet auch der Buch-Knopf
links im Viewer.
