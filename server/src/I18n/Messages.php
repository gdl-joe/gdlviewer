<?php

declare(strict_types=1);

namespace GdlWeb\I18n;

/**
 * English wording of the server's messages (interpreter errors and warnings, API and admin answers). The messages are
 * made in German throughout the code; api.php translates the answer when the interface asks with ?lang=en — after the
 * result cache, so one calculation serves both languages. Patterns are tried in order (the more specific first);
 * a message without a pattern stays German. PRINT output and texts of the objects themselves are never translated.
 */
final class Messages
{
    /** @var list<array{0: string, 1: string}> regex (without delimiters, whole message) → English with $1 … */
    private const array PATTERNS = [
        // ---- values and expressions
        ['Nicht initialisierte Variable (.+)', 'Uninitialized variable $1'],
        ['Nicht initialisiertes Array-Element (.+)', 'Uninitialized array element $1'],
        ['Array-Index größer als die Array-Dimension: (.+)', 'Array index larger than the array dimension: $1'],
        ['Array-Index außerhalb des Bereichs: (.+)', 'Array index out of range: $1'],
        ['(.+) ist kein Array \(DIM fehlt\)', '$1 is not an array (DIM missing)'],
        ['(.+): (.+) ist kein Array', '$1: $2 is not an array'],
        ['(.+) ist kein Array', '$1 is not an array'],
        ['(.+) ist kein Dictionary', '$1 is not a dictionary'],
        ['Schlüssel (.+) existiert nicht', 'Key $1 does not exist'],
        ['(.+) existiert nicht', '$1 does not exist'],
        ['Array (.+) ohne Index verwendet', 'Array $1 used without an index'],
        ['Inkompatible Array-Dimensionen: (.+)', 'Incompatible array dimensions: $1'],
        ['Array/Dictionary als Wahrheitswert verwendet', 'Array/dictionary used as a truth value'],
        ['Zahl erwartet, Array/Dictionary gefunden', 'Number expected, array/dictionary found'],
        ['Zahl erwartet, Zeichenkette gefunden', 'Number expected, string found'],
        ['Zeichenkette erwartet, Array/Dictionary gefunden', 'String expected, array/dictionary found'],
        ['Zeichenkette erwartet, Zahl gefunden', 'String expected, number found'],
        ['Vergleich mit Array/Dictionary', 'Comparison with an array/dictionary'],
        ['Vergleich von Zahl und Zeichenkette', 'Comparison of a number and a string'],
        ['Falsche Formatangabe in der STR-Funktion', 'Wrong format in the STR function'],
        ['STR: ungültiges Format "(.*)"', 'STR: invalid format "$1"'],
        ['STR: unbekannte Einheit "(.*)" im Format "(.*)"', 'STR: unknown unit "$1" in the format "$2"'],
        ['STR: Format muss eine Zeichenkette sein \(Zahl gefunden\)', 'STR: the format must be a string (number found)'],
        ['STR: falsche Anzahl Parameter', 'STR: wrong number of parameters'],
        ['Division durch Null \(MOD\)', 'Division by zero (MOD)'],
        ['Division durch Null', 'Division by zero'],
        ['(ASN|ACS): Argument außerhalb \[-1, 1\]', '$1: argument outside [-1, 1]'],
        ['SQR: negatives Argument', 'SQR: negative argument'],
        ['(LOG|LGT): Argument muss positiv sein', '$1: argument must be positive'],
        ['GET/USE: nur (\d+) Werte im Puffer, (\d+) angefordert', 'GET/USE: only $1 values in the buffer, $2 requested'],
        ['Variable als Rückgabeparameter erwartet', 'Variable expected as return parameter'],
        // ---- functions, requests, attributes
        ['(.+)\("(.*)"\) wird noch nicht unterstützt – liefert 0', '$1("$2") is not supported yet – returns 0'],
        ['Funktion (.+) wird noch nicht unterstützt – liefert 0', 'Function $1 is not supported yet – returns 0'],
        ['LIBRARYGLOBAL\("(.*)", "(.*)"\) nicht verfügbar – liefert 0', 'LIBRARYGLOBAL("$1", "$2") not available – returns 0'],
        ['IND\((.+), "(.*)"\): Attribut nicht vorhanden – liefert 0', 'IND($1, "$2"): attribute does not exist – returns 0'],
        ['STW \(Textbreite\) wird geschätzt', 'STW (text width) is estimated'],
        ['(\w+): Parameter fehlt', '$1: parameter missing'],
        ['(\w+): Name fehlt', '$1: name missing'],
        ['(\w+): Format fehlt', '$1: format missing'],
        ['(\w+): Arrayname erwartet', '$1: array name expected'],
        ['(HASKEY|REMOVEKEY): Dictionary-Pfad erwartet', '$1: dictionary path expected'],
        // ---- commands
        ['(.+): zu wenige Parameter \(mindestens (\d+) erwartet, (\d+) angegeben\)', '$1: too few parameters (at least $2 expected, $3 given)'],
        ['(.+): zu wenige Parameter \((\d+) erwartet, (\d+) angegeben\)', '$1: too few parameters ($2 expected, $3 given)'],
        ['(.+): zu viele Parameter \((\d+) erwartet, (\d+) angegeben\)', '$1: too many parameters ($2 expected, $3 given)'],
        ['(.+): zu wenige Parameter', '$1: too few parameters'],
        ['Befehl (\S+) wird noch nicht unterstützt \(unbekannte Attributart\) – ignoriert', 'Command $1 is not supported yet (unknown attribute kind) – ignored'],
        ['Befehl (\S+) wird noch nicht unterstützt \(später\) – ignoriert', 'Command $1 is not supported yet (later) – ignored'],
        ['Befehl (\S+) wird noch nicht unterstützt \((.*)\) – ignoriert', 'Command $1 is not supported yet ($2) – ignored'],
        ['Unbekannter oder noch nicht unterstützter Befehl (\S+) – ignoriert', 'Unknown or not yet supported command $1 – ignored'],
        ['PEN (.+) \(< 1\)', 'PEN $1 (< 1)'],
        ['Zu viele Elemente \(Limit (\d+)\)', 'Too many elements (limit $1)'],
        ['Schnitthöhen von PROJECT2\{4\} nicht aufsteigend angegeben', 'Cut plane heights of PROJECT2{4} not given in ascending order'],
        ['PLACEGROUP: Gruppe "(.*)" nicht definiert', 'PLACEGROUP: group "$1" not defined'],
        ['Gruppe "(.*)" nicht definiert', 'Group "$1" not defined'],
        ['DEL (\d+): nur (\d+) Transformationen vorhanden', 'DEL $1: only $2 transformations exist'],
        ['FOR: STEP darf nicht 0 sein', 'FOR: STEP must not be 0'],
        ['NEXT ohne aktives FOR – ignoriert', 'NEXT without an active FOR – ignored'],
        ['Sprungmarke (.+) nicht gefunden', 'Label $1 not found'],
        ['GOSUB-Verschachtelung zu tief', 'GOSUB nesting too deep'],
        ['RETURN ohne GOSUB', 'RETURN without GOSUB'],
        ['Ausführungslimit erreicht – mögliche Endlosschleife', 'Execution limit reached – possible endless loop'],
        ['Fehlende Parameternamen: PARAMETERS braucht name = wert', 'Missing parameter names: PARAMETERS needs name = value'],
        ['PARAMETERS: unbekannter Parameter (.+) ignoriert', 'PARAMETERS: unknown parameter $1 ignored'],
        ['Parameter-Skript nach (\d+) Durchläufen nicht stabil', 'Parameter script not stable after $1 runs'],
        // ---- files, channels, add-ons
        ['OPEN: Add-On "(.*)" wird nicht unterstützt', 'OPEN: add-on "$1" is not supported'],
        ['OPEN: "(.*)" ist nicht in der Bibliothek', 'OPEN: "$1" is not in the library'],
        ['OPEN: Lesen von "(.*)" wird nur aus der Bibliothek unterstützt \(LIBRARY\)', 'OPEN: reading "$1" is supported from the library only (LIBRARY)'],
        ['OUTPUT: Kanal (.+) ist nicht geöffnet', 'OUTPUT: channel $1 is not open'],
        ['INPUT: Kanal (.+) ist nicht zum Lesen geöffnet – liefert 0', 'INPUT: channel $1 is not open for reading – returns 0'],
        ['INITADDONSCOPE: Add-on "(.*)" wird nicht unterstützt', 'INITADDONSCOPE: add-on "$1" is not supported'],
        ['(PREPAREFUNCTION|CALLFUNCTION): Kanal (.+) ist nicht geöffnet', '$1: channel $2 is not open'],
        ['PREPAREFUNCTION (\S+): Container "(.*)" gibt es nicht', 'PREPAREFUNCTION $1: container "$2" does not exist'],
        ['PREPAREFUNCTION (Store|StorePolyline): kein Quellcontainer gesetzt', 'PREPAREFUNCTION $1: no source container set'],
        ['PREPAREFUNCTION: "(.*)" wird nicht unterstützt', 'PREPAREFUNCTION: "$1" is not supported'],
        ['CALLFUNCTION: Operation "(.*)" wird nicht unterstützt', 'CALLFUNCTION: operation "$1" is not supported'],
        ['CALLFUNCTION: Polygon "(.*)" nicht im Quellcontainer', 'CALLFUNCTION: polygon "$1" not in the source container'],
        ['CALLFUNCTION: Polylinie "(.*)" nicht im Quellcontainer', 'CALLFUNCTION: polyline "$1" not in the source container'],
        ['CALLFUNCTION: Polygon "(.*)" nicht gefunden', 'CALLFUNCTION: polygon "$1" not found'],
        ['CALLFUNCTION: Polylinie "(.*)" nicht gefunden', 'CALLFUNCTION: polyline "$1" not found'],
        ['CALLFUNCTION: kein Zielcontainer gesetzt', 'CALLFUNCTION: no target container set'],
        // ---- macros
        ['Makro "(.*)" nicht gefunden – übersprungen', 'Macro "$1" not found – skipped'],
        ['Makro "(.*)" nicht verfügbar – übersprungen', 'Macro "$1" not available – skipped'],
        ['Makro "(.*)" nur ohne Groß-/Kleinschreibung gefunden \((.*)\)', 'Macro "$1" found only ignoring case ($2)'],
        ['Makroaufrufe zu tief verschachtelt \((\d+)\)', 'Macro calls nested too deeply ($1)'],
        ['Makro (.+): kein Parameter (.+) – Wert übersprungen', 'Macro $1: no parameter $2 – value skipped'],
        ['Makro (.+) hat keinen Parameter (.+)', 'Macro $1 has no parameter $2'],
        // ---- parsing
        ['DEFINE (\S+) "(.*)": Name schon in Zeile (\d+) definiert', 'DEFINE $1 "$2": name already defined in line $3'],
        ['Anweisung erwartet', 'Statement expected'],
        ['Ausdruck erwartet', 'Expression expected'],
        ['Zahl erwartet', 'Number expected'],
        ['Variablenname erwartet', 'Variable name expected'],
        ['Schlüsselname nach "\." erwartet', 'Key name expected after "."'],
        ['DICT: Name erwartet', 'DICT: name expected'],
        ['CALL: Parametername erwartet', 'CALL: parameter name expected'],
        ['THEN fehlt nach IF', 'THEN missing after IF'],
        ['FOR: Variable erwartet', 'FOR: variable expected'],
        ['FOR: TO fehlt', 'FOR: TO missing'],
        ['DIM: Arrayname erwartet', 'DIM: array name expected'],
        ['RANGE: (.+) oder (.+) erwartet', 'RANGE: $1 or $2 expected'],
        ['(ELSE|ENDIF) ohne zugehöriges IF', '$1 without matching IF'],
        ['NEXT ohne zugehöriges FOR', 'NEXT without matching FOR'],
        ['ENDWHILE ohne zugehöriges WHILE', 'ENDWHILE without matching WHILE'],
        ['WHILE ohne DO bzw. ohne abschließendes DO', 'WHILE without DO or without the closing DO'],
        ['UNTIL ohne REPEAT', 'UNTIL without REPEAT'],
        ['(.+) fehlt \(Block beginnt hier\)', '$1 missing (block starts here)'],
        ["Unerwartetes Zeichen '(.*)' im Ausdruck", "Unexpected character '$1' in the expression"],
        ["Unerwartetes '(.*)' am Ende der Anweisung", "Unexpected '$1' at the end of the statement"],
        ['Unerwartetes Zeichen außerhalb einer Zeichenkette', 'Unexpected character outside a string'],
        ["Unerwartetes Zeichen '(.*)'", "Unexpected character '$1'"],
        ["'(.+)' erwartet", "'$1' expected"],
        ['Zeichenkette nicht geschlossen', 'String not closed'],
        ['Ungültige Zahl', 'Invalid number'],
        ['Interner Fehler: (.+)', 'Internal error: $1'],
        // ---- object, storage, import
        ['Parameters\.xml ist kein gültiges XML', 'Parameters.xml is not valid XML'],
        ['Parameters\.xml: Abschnitt <Parameters> fehlt', 'Parameters.xml: section <Parameters> missing'],
        ['Objekt zu groß für den Arbeitsspeicher des Servers \(PHP memory_limit\)', 'Object too large for the server’s memory (PHP memory_limit)'],
        ['Rechenzeit des Servers überschritten \(PHP max_execution_time\) – Objekt zu aufwendig oder Endlosschleife', 'Server time limit exceeded (PHP max_execution_time) – object too complex or endless loop'],
        ['Interner Fehler', 'Internal error'],
        ['Objekt nicht gefunden', 'Object not found'],
        ['Bild nicht gefunden', 'Image not found'],
        ['Unbekannte Aktion', 'Unknown action'],
        ['Live-Vorschau nicht aktiv', 'Live preview not active'],
        ['Kein Objekt gefunden \(src\)', 'No object found (src)'],
        ['Zu viele Anfragen – bitte kurz warten', 'Too many requests – please wait a moment'],
        ['Zu viele Uploads – bitte kurz warten', 'Too many uploads – please wait a moment'],
        ['Ordner-Upload ist auf diesem Server nicht freigeschaltet', 'Folder upload is not enabled on this server'],
        ['Upload abgelaufen – bitte den Ordner erneut öffnen', 'Upload expired – please open the folder again'],
        ['Keine oder zu viele Dateien \(höchstens (\d+)\)', 'No or too many files (at most $1)'],
        ['Der Server ist gerade ausgelastet – bitte später erneut versuchen', 'The server is busy – please try again later'],
        ['Dateien zu groß \(je Datei 2 MB, zusammen 10 MB\)', 'Files too large (2 MB per file, 10 MB in total)'],
        ['Keine GDL-Objekte gefunden \(erwartet: 02_source-Ordner mit 1-Master-Script\.gdl … oder HSF-Ordner mit scripts/ und paramlist\.xml\)', 'No GDL objects found (expected: 02_source folders with 1-Master-Script.gdl … or HSF folders with scripts/ and paramlist.xml)'],
        ['Ablage nicht möglich', 'Cannot store the files'],
        ['LP_XMLConverter nicht gefunden – (.*)', 'LP_XMLConverter not found – GSM files can only be read with Archicad or Graphisoft’s GDL LibDev toolkit installed (path in config.json "converter" or by LP_XMLCONVERTER)'],
        ['Umwandlung fehlgeschlagen: (.*)', 'Conversion failed: $1'],
        ['Container lässt sich nicht auspacken: (.*)', 'The container cannot be unpacked: $1'],
        ['Kennung doppelt – Eintrag übersprungen', 'Id used twice – entry skipped'],
        ['Ungültige Kennung', 'Invalid id'],
        ['Pfad nicht gefunden: (.*)', 'Path not found: $1'],
        ['Erwartet genau einen Bibliotheksordner in 01_gsms: (.*)', 'Expected exactly one library folder in 01_gsms: $1'],
        // ---- admin page
        ['Die Verwaltung ist auf diesem Server nicht eingerichtet \(Passwort in config\.json, siehe Handbuch\)', 'Administration is not set up on this server (password in config.json, see the manual)'],
        ['Ungültige Anfrage', 'Invalid request'],
        ['Bitte anmelden', 'Please log in'],
        ['Der Hauptordner wird hier nur gelesen – Ordner und Dateien bitte im Finder bzw\. Explorer ändern', 'The main folder is only read here – please change folders and files in Finder or Explorer'],
        ['Zu viele Versuche – bitte eine Minute warten', 'Too many attempts – please wait a minute'],
        ['Passwort falsch', 'Wrong password'],
        ['Sitzung kann nicht gespeichert werden', 'The session cannot be stored'],
        ['Keine Objekte im Ordner', 'No objects in the folder'],
        ['Ordner nicht gefunden', 'Folder not found'],
        ['Name fehlt oder ist zu lang \(höchstens 80 Zeichen\)', 'Name missing or too long (at most 80 characters)'],
        ['Diese Sammlung kommt mit dem Programmpaket und lässt sich hier nur ausblenden', 'This collection comes with the program package and can only be hidden here'],
        ['Diese Sammlung kommt mit dem Programmpaket – Objekte bitte in eine eigene Sammlung hochladen', 'This collection comes with the program package – please upload objects into a collection of your own'],
        ['Dateien zu groß \(je Datei 5 MB, je Sendung 20 MB\)', 'Files too large (5 MB per file, 20 MB per upload)'],
        ['Objekt gehört nicht zu dieser Sammlung', 'The object does not belong to this collection'],
        ['ZIP wird auf diesem Server nicht unterstützt – bitte den Ordner wählen', 'ZIP is not supported on this server – please choose the folder'],
        ['ZIP-Datei ist beschädigt', 'The ZIP file is damaged'],
        ['Datei im ZIP zu groß: (.*)', 'File in the ZIP too large: $1'],
        ['Ungültige Sammlung', 'Invalid collection'],
        ['Ordner kann nicht angelegt werden', 'The folder cannot be created'],
        // ---- config.json (status bar of the own computer)
        ['config\.json ist kein gültiges JSON und wird ignoriert – Zeile (\d+), Spalte (\d+): (.*)', 'config.json is not valid JSON and is ignored – line $1, column $2: $3'],
    ];

    /** Pieces of a reading report ("12 Objekte, 12 neu eingelesen, 18 Bilder, 1 Textdateien, 3 Probleme"). */
    private const array REPORT = ['Objekte' => 'objects', 'neu eingelesen' => 'read again', 'entfernt' => 'removed', 'Bilder' => 'images',
        'Textdateien' => 'text files', 'Probleme' => 'problems'];

    public static function en(string $de): string
    {
        foreach (self::PATTERNS as [$pattern, $en]) {
            // "~" as delimiter: the patterns contain "/" (GET/USE, Array/Dictionary, Groß-/Kleinschreibung)
            $out = preg_replace('~^' . $pattern . '$~su', $en, $de, 1, $count);
            if ($count > 0 && is_string($out)) {
                return $out;
            }
        }
        if (preg_match('/^\d+ Objekte(, |$)/u', $de) === 1) {
            return strtr($de, self::REPORT);
        }

        return $de;
    }

    /**
     * The messages of an API answer in English: "error" (text or {message}), every "message" (warnings, sync results),
     * nested in any depth. PRINT output ("prints" → "text") and object data stay as they are.
     *
     * @param array<string|int, mixed> $payload
     * @return array<string|int, mixed>
     */
    public static function translate(array $payload): array
    {
        foreach ($payload as $k => $v) {
            if ($k === 'prints' || $k === 'parameters' || $k === 'ui' && is_array($v) && isset($v['elements'])) {
                // object texts; only the dialog's error is a message
                if ($k === 'ui' && isset($v['error']) && is_array($v['error'])) {
                    $payload[$k]['error'] = self::translate($v['error']);
                }
                continue;
            }
            if (is_string($v) && ($k === 'error' || $k === 'message')) {
                $payload[$k] = self::en($v);
            } elseif (is_array($v)) {
                $payload[$k] = self::translate($v);
            }
        }

        return $payload;
    }
}
