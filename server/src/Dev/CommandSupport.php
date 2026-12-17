<?php

declare(strict_types=1);

namespace GdlWeb\Dev;

/**
 * Which GDL commands, variants and functions the viewer supports — read from its own code, so the
 * lists stay right after every extension. Used by bin/command-coverage.php (analyse/befehlsabdeckung.md)
 * and bin/command-support.php (appendix of the manual).
 */
final class CommandSupport
{
    /** statements handled by the interpreter itself */
    public const array CONTROL = ['IF', 'THEN', 'ELSE', 'ENDIF', 'FOR', 'NEXT', 'WHILE', 'ENDWHILE', 'DO', 'REPEAT', 'UNTIL', 'GOTO', 'GOSUB', 'RETURN',
        'END', 'EXIT', 'DIM', 'DICT', 'PARAMETERS', 'VALUES', 'LOCK', 'HIDEPARAMETER', 'CALL', 'PRINT', 'PUT', 'OUTPUT', 'CLOSE', 'DEL',
        'GROUP', 'ENDGROUP', 'PLACEGROUP', 'KILLGROUP', 'PARAGRAPH', 'ENDPARAGRAPH', 'TEXTBLOCK', 'UI_TOOLTIP', 'LET',
        'PREPAREFUNCTION', 'CLOSEADDONSCOPE', 'FRAGMENT2'];

    /** recognised, but not complete or without the full visible result */
    public const array PARTIAL = [
        'DEFINE' => 'SYMBOL_FILL als Bitmuster, SYMBOL_LINE als Volllinie', 'SET' => 'STYLE/MATERIAL/FILL/LINE_TYPE/BUILDING_MATERIAL',
        'HOTLINE2' => 'nicht ausgewertet (Bearbeitungshilfe)', 'HOTARC2' => 'nicht ausgewertet (Bearbeitungshilfe)',
        'HOTLINE' => 'nicht ausgewertet (Bearbeitungshilfe)', 'HOTARC' => 'nicht ausgewertet (Bearbeitungshilfe)',
        'OPEN' => 'nur TEXT-Add-on', 'REQUEST' => 'nur ein Teil der Abfragen',
        'CALLFUNCTION' => 'PolyOperations ohne Dictionary-Varianten; Startpunkt Boolescher Ergebnisse kann abweichen',
        'PREPAREFUNCTION' => 'PolyOperations ohne StoreDictPolygon/StoreDictPolyline',
        'SWEEPGROUP' => 'Farbe/Material der neuen Flächen ({3}+) nicht ausgewertet',
        'EXTRUDEDSHELL' => 'Seitenmaterialien 2–4 nicht ausgewertet', 'REVOLVEDSHELL' => 'Seitenmaterialien 2–4 nicht ausgewertet; negativer Drehwinkel: Endflächen radial',
        'REVOLVEDSHELLANGULAR' => 'Seitenmaterialien 2–4 nicht ausgewertet',
        'FRAGMENT2' => 'Schraffurlage und Bilder des 2D-Symbols nicht ausgewertet; Text einzeilig',
        'VECT' => 'Normale wird neu berechnet', 'COOR' => 'Texturprojektion nicht ausgewertet', 'TEVE' => 'Texturkoordinaten nicht ausgewertet',
        'MODEL' => 'gelesen, nicht ausgewertet', 'SHADOW' => 'gelesen, nicht ausgewertet', 'DRAWINDEX' => 'gelesen, nicht ausgewertet',
        'TEXT' => '3D: Umrisse aus der Browserschrift', 'RICHTEXT2' => 'Breiten aus Arial-Laufweiten',
        'LINE_PROPERTY' => 'gelesen, nicht ausgewertet', 'APPLICATION_QUERY' => 'liefert 0', 'INPUT' => 'nur Textdateien der Bibliothek (OPEN … LIBRARY)', 'LIBRARYGLOBAL' => 'Tabelle + MVO-Objekte',
        'PICTURE' => 'Maske nicht ausgewertet', 'PICTURE2' => 'Maske nicht ausgewertet',
    ];

    /** accepted without a visible effect in a viewer (dependencies, debugging, add-on scope, other windows) */
    public const array NO_EFFECT = ['FILE_DEPENDENCE' => 'Archivierung', 'BREAKPOINT' => 'Debugger', 'SETMIGRATIONGUID' => 'Migration',
        'LIGHT' => 'nur Fotorendering', 'WALLHOLE' => 'schneidet nur die Wand', 'WALLNICHE' => 'schneidet nur die Wand',
        'SECT_FILL' => 'nur Schnittfenster', 'SECT_ATTRS' => 'nur Schnittfenster'];

    /** variants {n} handled by the interpreter and the function library (scene and dialog variants are read from their VARIANTS) */
    private const array OWN_VARIANTS = ['VALUES' => [2], 'STYLE' => [2], 'STR' => [2], 'REQUEST' => [2, 3, 4, 5, 6, 7, 8, 9], 'SWEEPGROUP' => [2, 3, 4, 5]];

    /**
     * @return array{commands: array<string, true>, functions: array<string, true>, pending: list<string>,
     *     variants: array<string, list<int>>}
     */
    public static function read(string $srcDir): array
    {
        $file = fn (string $f): string => (string) file_get_contents("$srcDir/$f");
        $cases = function (string $f) use ($file): array {
            preg_match_all("/case '([A-Z0-9_]+)'/", $file($f), $m);

            return array_values(array_unique($m[1]));
        };
        $constKeys = function (string $f, string $const) use ($file): array {
            if (preg_match('/const array ' . $const . ' = \[(.*?)\];/s', $file($f), $m) !== 1) {
                return [];
            }
            preg_match_all("/'([A-Z0-9_]+)'\s*(=>)?/", $m[1], $k);

            return array_values(array_unique($k[1]));
        };
        /** VARIANTS = ['CMD' => [2, 3], …] of a scene or dialog class */
        $variants = function (string $f) use ($file): array {
            if (preg_match('/const array VARIANTS = \[(.*?)\];/s', $file($f), $m) !== 1) {
                return [];
            }
            preg_match_all("/'([A-Z0-9_]+)'\s*=>\s*\[([0-9,\s]*)\]/", $m[1], $k, PREG_SET_ORDER);
            $out = [];
            foreach ($k as [, $name, $list]) {
                $out[$name] = array_map('intval', array_filter(array_map('trim', explode(',', $list)), 'strlen'));
            }

            return $out;
        };
        $commands = array_merge(self::CONTROL, $constKeys('Gdl/Interpreter.php', 'ATTRIBUTE_COMMANDS'), $constKeys('Gdl/Interpreter.php', 'TRANSFORMS'),
            $cases('Gdl/Geometry/Scene3D.php'), $cases('Gdl/Geometry/Scene2D.php'), $cases('Gdl/Ui/DialogBuilder.php'));
        $pending = $constKeys('Gdl/Interpreter.php', 'PENDING');
        $done = array_fill_keys($commands, true);
        foreach ($pending as $p) {
            unset($done[$p]);
        }

        return [
            'commands' => $done,
            'functions' => array_fill_keys($cases('Gdl/Functions.php'), true),
            'pending' => $pending,
            'variants' => $variants('Gdl/Geometry/Scene3D.php') + $variants('Gdl/Geometry/Scene2D.php') + $variants('Gdl/Ui/DialogBuilder.php') + self::OWN_VARIANTS,
        ];
    }
}
