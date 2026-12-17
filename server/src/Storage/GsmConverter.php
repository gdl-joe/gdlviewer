<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use RuntimeException;

/**
 * Compiled library part (.gsm) → source folder in 02_source layout, with Archicad's
 * LP_XMLConverter (libpart2xml). Splits scripts and parameter list like
 * the usual script names (Script_1D → 1-Master-Script.gdl …).
 * Converter: "converter" in config.json, else $LP_XMLCONVERTER (e.g. standalone from the LibDev toolkit, no
 * Archicad needed), else the one inside Archicad 27. Runs on the developer's computer, not on the web server.
 */
final class GsmConverter
{
    public const string WINDOW_DOOR_GUID = 'F6AE9687-2BC7-4D47-88C9-8F793E1DE2D6';

    private const array SCRIPTS = [
        '1-Master-Script.gdl' => 'Script_1D', '2-Parameter-Script.gdl' => 'Script_VL', '3-2D-Script.gdl' => 'Script_2D',
        '4-3D-Script.gdl' => 'Script_3D', '5-Interface-Script.gdl' => 'Script_UI', '6-Properties-Script.gdl' => 'Script_PR',
        '7-Forward-Script.gdl' => 'Script_FWM', '8-Backward-Script.gdl' => 'Script_BWM',
    ];

    public static function converter(): string
    {
        $candidates = [(string) \GdlWeb\Settings::converter(), (string) getenv('LP_XMLCONVERTER'), ...self::installed()];
        foreach ($candidates as $c) {
            if ($c !== '' && is_executable($c)) {
                return $c;
            }
        }

        throw new RuntimeException('LP_XMLConverter nicht gefunden – GSM-Dateien lassen sich nur mit installiertem Archicad oder dem GDL-LibDev-Toolkit von Graphisoft lesen (Pfad in config.json "converter" oder per LP_XMLCONVERTER)');
    }

    /**
     * LP_XMLConverter of the installed Archicad versions, newest first — a newer converter also reads GSM of older
     * versions. macOS: /Applications/Graphisoft/<folder>/<Archicad nn>.app/… (two layouts, see below); Windows: C:\Program Files\Graphisoft\
     * <Archicad nn>\LP_XMLConverter.exe (confirmed for Archicad 26–28, 2026-10-19; 29/30 not checked).
     *
     * @return list<string>
     */
    public static function installed(): array
    {
        // up to Archicad 29 inside LP_XMLConverter.app, from Archicad 30 the bare program next to Archicad itself
        $found = [
            ...(glob('/Applications/Graphisoft/*/*.app/Contents/MacOS/LP_XMLConverter.app/Contents/MacOS/LP_XMLConverter') ?: []),
            ...(glob('/Applications/Graphisoft/*.app/Contents/MacOS/LP_XMLConverter.app/Contents/MacOS/LP_XMLConverter') ?: []),
            ...array_filter(glob('/Applications/Graphisoft/*/*.app/Contents/MacOS/LP_XMLConverter') ?: [], 'is_file'),
            ...array_filter(glob('/Applications/Graphisoft/*.app/Contents/MacOS/LP_XMLConverter') ?: [], 'is_file'),
        ];
        if (DIRECTORY_SEPARATOR === '\\') {
            foreach ([getenv('ProgramFiles') ?: 'C:\\Program Files', getenv('ProgramW6432') ?: ''] as $pf) {
                if ($pf !== '') {
                    array_push($found, ...(glob(str_replace('\\', '/', $pf) . '/Graphisoft/*/LP_XMLConverter.exe') ?: []));
                }
            }
        }
        // the version is the number in the name of the Archicad app or folder ("Archicad 29.app", "Archicad 27")
        $version = function (string $path): int {
            preg_match_all('/Archi[Cc][Aa][Dd] (\d+)/', $path, $m);
            return (int) ($m[1] ? max($m[1]) : 0);
        };
        $found = array_values(array_unique($found));
        usort($found, fn ($a, $b) => $version($b) <=> $version($a));

        return $found;
    }

    /**
     * Convert into $target (created); throws if the GSM cannot be read (e.g. password protected).
     *
     * @return array{placeable: bool, ancestry: list<string>, wallOpening: bool}
     */
    public static function toSource(string $gsm, string $target): array
    {
        $xmlFile = sys_get_temp_dir() . '/gdlweb-gsm-' . bin2hex(random_bytes(6)) . '.xml';
        exec(escapeshellarg(self::converter()) . ' libpart2xml ' . escapeshellarg($gsm) . ' ' . escapeshellarg($xmlFile) . ' 2>&1', $out, $code);
        $xml = is_file($xmlFile) ? simplexml_load_file($xmlFile, options: LIBXML_NOCDATA | LIBXML_NONET) : false;
        @unlink($xmlFile);
        if ($code !== 0 || $xml === false) {
            $why = preg_grep('/password|error/i', $out);
            throw new RuntimeException('Umwandlung fehlgeschlagen' . ($why ? ': ' . trim((string) end($why)) : " (Code $code)"));
        }

        return self::write($xml, $target);
    }

    /**
     * GSM → HSF folder (scripts, paramlist, images/GDLPict_<n>.tif, libpartdata.xml) — used for the embedded
     * pictures, which libpart2xml leaves out. Throws if the GSM cannot be read.
     */
    public static function toHsf(string $gsm, string $target): void
    {
        exec(escapeshellarg(self::converter()) . ' libpart2hsf ' . escapeshellarg($gsm) . ' ' . escapeshellarg($target) . ' 2>&1', $out, $code);
        if ($code !== 0 || !is_file("$target/libpartdata.xml")) {
            $why = preg_grep('/password|error/i', $out);
            throw new RuntimeException('HSF-Umwandlung fehlgeschlagen' . ($why ? ': ' . trim((string) end($why)) : " (Code $code)"));
        }
    }

    /**
     * Library-part XML (05_library_xml, the input of x2g) → source folder — for parts whose GSM is password
     * protected but whose XML holds the scripts in plain text (label symbols, 2026-10-08).
     *
     * @return array{placeable: bool, ancestry: list<string>, wallOpening: bool}
     */
    public static function fromXml(string $xmlFile, string $target): array
    {
        $xml = is_file($xmlFile) ? simplexml_load_file($xmlFile, options: LIBXML_NOCDATA | LIBXML_NONET) : false;
        $scripts = $xml === false ? [] : array_filter(array_values(self::SCRIPTS), fn ($tag) => isset($xml->{$tag}));
        if ($xml === false || $scripts === []) {
            throw new RuntimeException('Library-XML ohne lesbare Skripte: ' . basename($xmlFile));
        }

        return self::write($xml, $target);
    }

    /** @return array{placeable: bool, ancestry: list<string>, wallOpening: bool} */
    private static function write(\SimpleXMLElement $xml, string $target): array
    {
        if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
            throw new RuntimeException("Ordner kann nicht angelegt werden: $target");
        }
        foreach (self::SCRIPTS as $file => $tag) {
            file_put_contents("$target/$file", isset($xml->{$tag}) ? (string) $xml->{$tag} : '');
        }
        $drawing = isset($xml->Drawing) ? \GdlWeb\Gdl\Geometry\Symbol2D::extract((string) $xml->Drawing->asXML()) : null;
        if ($drawing !== null) {
            file_put_contents("$target/" . \GdlWeb\Gdl\Geometry\Symbol2D::FILE, $drawing);
        }
        $params = $xml->ParamSection ?? null;
        file_put_contents("$target/" . ObjectStore::PARAMETERS_FILE, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . ($params !== null ? $params->asXML() : '<ParamSection><Parameters/></ParamSection>'));
        $ancestry = [];
        foreach ($xml->Ancestry->MainGUID ?? [] as $g) {
            $ancestry[] = strtoupper((string) $g);
        }

        return [
            'placeable' => ((string) ($xml['IsPlaceable'] ?? 'true')) !== 'false',
            'ancestry' => $ancestry,
            'wallOpening' => in_array(self::WINDOW_DOOR_GUID, $ancestry, true),
        ];
    }
}
