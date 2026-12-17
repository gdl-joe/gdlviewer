<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use GdlWeb\Settings;

/**
 * Translations of Archicad packages (.libpack): the dictionaries of a package (Localization/Dictionaries, gettext
 * .po) are kept next to its unpacked objects in <storage>/lcf/<library>/.lokalisierung (LibPack::unpack):
 *
 *   symbolStrings<CC>.po  msgctxt "Script String"          → localized strings of the scripts, _("…") in GDL
 *                         msgctxt "Parameter Description"  → descriptions of the parameters
 *   fileNames<CC>.po      msgctxt "File Name"              → names of the library parts
 *
 * <CC> is Archicad's country code; the viewer's German is GER, its English INT. A string without a translation
 * stays as it is in the script (English in Graphisoft's packages) — as in an Archicad of that language.
 */
final class ObjectTexts
{
    public const string FOLDER = '.lokalisierung';

    /** Archicad country code of each language of the viewer. */
    public const array CODES = ['de' => 'GER', 'en' => 'INT'];

    /** Language of the request (api.php from ?lang=; the viewer sends lang=en for English). */
    public static string $language = 'de';

    /** @var array<string, array{script: array<string, string>, params: array<string, string>, files: array<string, string>}> per library and language */
    private static array $loaded = [];

    /**
     * The translations of these libraries, the first one winning (the object's library, then its packages).
     *
     * @param list<string> $libraries
     * @return array{script: array<string, string>, params: array<string, string>, files: array<string, string>}
     */
    public static function forLibraries(array $libraries, ?string $language = null): array
    {
        $code = self::CODES[$language ?? self::$language] ?? self::CODES['de'];
        $out = ['script' => [], 'params' => [], 'files' => []];
        foreach ($libraries as $lib) {
            $t = self::$loaded["$lib:$code"] ??= self::load(Settings::storage() . "/lcf/$lib/" . self::FOLDER, $code);
            foreach ($t as $kind => $map) {
                $out[$kind] += $map;
            }
        }

        return $out;
    }

    /** @return array{script: array<string, string>, params: array<string, string>, files: array<string, string>} */
    public static function load(string $dir, string $code): array
    {
        $out = ['script' => [], 'params' => [], 'files' => []];
        if (!is_dir($dir)) {
            return $out;
        }
        $kinds = ['Script String' => 'script', 'Parameter Description' => 'params', 'File Name' => 'files'];
        foreach (["$dir/symbolStrings$code.po", "$dir/fileNames$code.po"] as $file) {
            foreach (self::parsePo((string) @file_get_contents($file)) as [$ctx, $id, $str]) {
                if (isset($kinds[$ctx]) && $str !== '' && $id !== '') {
                    $out[$kinds[$ctx]][$id] ??= $str;
                }
            }
        }

        return $out;
    }

    /**
     * Entries of a gettext file: msgctxt, msgid, msgstr — each "…" possibly continued on the following lines.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function parsePo(string $text): array
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $entries = [];
        $cur = ['msgctxt' => '', 'msgid' => '', 'msgstr' => ''];
        $field = null;
        $flush = function () use (&$cur, &$entries, &$field): void {
            if ($cur['msgid'] !== '' || $cur['msgstr'] !== '') {
                $entries[] = [$cur['msgctxt'], $cur['msgid'], $cur['msgstr']];
            }
            $cur = ['msgctxt' => '', 'msgid' => '', 'msgstr' => ''];
            $field = null;
        };
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                if ($line === '') {
                    $flush();
                }
                continue;
            }
            if (preg_match('/^(msgctxt|msgid|msgstr)\s+"(.*)"$/s', $line, $m) === 1) {
                if ($m[1] === 'msgctxt' || ($m[1] === 'msgid' && $field === 'msgstr')) {
                    $flush();
                }
                $field = $m[1];
                $cur[$field] = self::unquote($m[2]);
            } elseif ($field !== null && preg_match('/^"(.*)"$/s', $line, $m) === 1) {
                $cur[$field] .= self::unquote($m[1]);
            }
        }
        $flush();

        return $entries;
    }

    /** Name of a package in a language (localizedPackageNames.json of the package), null when it has none. */
    public static function packageName(string $library, ?string $language = null): ?string
    {
        $code = self::CODES[$language ?? self::$language] ?? self::CODES['de'];
        $names = self::$loaded["$library:names"] ??= ['script' => [], 'params' => [], 'files' => (array) (json_decode(
            (string) @file_get_contents(Settings::storage() . "/lcf/$library/" . self::FOLDER . '/localizedPackageNames.json'), true)['LocalizedPackageNames'] ?? [])];
        $name = $names['files'][$code] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The title of a library in the language of the viewer: a package keeps the name Archicad gives it in that
     * language, unless the title was changed (it is no longer the package's English name).
     */
    public static function title(string $library, string $title): string
    {
        $english = self::packageName($library, 'en');

        return $english !== null && $title === $english ? (self::packageName($library) ?? $title) : $title;
    }

    /** Tests: forget what was read. */
    public static function forget(): void
    {
        self::$loaded = [];
    }

    private static function unquote(string $s): string
    {
        return strtr($s, ['\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\t' => "\t"]);
    }
}
