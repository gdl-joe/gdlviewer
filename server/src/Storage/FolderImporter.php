<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use GdlWeb\Gdl\Geometry\Symbol2D;
use Throwable;

/**
 * Import any folder of library parts as one library — whatever form the decompiled parts have:
 *
 *   source   folder with Parameters.xml and 1-Master-Script.gdl … (02_source layout)
 *   hsf      HSF folder (LP_XMLConverter libpart2hsf): libpartdata.xml, paramlist.xml, scripts/1d.gdl …, images/
 *   xml      library-part XML (libpart2xml): one <Symbol> file with Script_1D … and ParamSection
 *   gsm      compiled .gsm (or a .zip holding one) — only where the LP_XMLConverter is installed
 *
 * The same name found in several forms: source before HSF before XML before GSM; placeable and subtype come
 * from the XML or HSF of the same name when the chosen form has none. Subfolders become folders in the
 * selection. Only objects whose files changed are imported again (stamp in meta.json); objects no longer
 * found are removed. Hidden files and folders are skipped, and what matches one of $exclude (name or
 * relative path, shell pattern).
 */
final class FolderImporter
{
    public const array KINDS = ['source' => 0, 'hsf' => 1, 'xml' => 2, 'gsm' => 3];

    /** Part of every object stamp: raise when an object has to be read again although its files did not change. */
    private const int STAMP_VERSION = 2; // 2: drawn 2D symbol

    /** HSF scripts/<x>.gdl → source file (also read by the live preview, Dev\DevStore) */
    public const array HSF_SCRIPTS = [
        '1d' => '1-Master-Script.gdl', 'vl' => '2-Parameter-Script.gdl', '2d' => '3-2D-Script.gdl', '3d' => '4-3D-Script.gdl',
        'ui' => '5-Interface-Script.gdl', 'pr' => '6-Properties-Script.gdl', 'fwm' => '7-Forward-Script.gdl', 'bwm' => '8-Backward-Script.gdl',
    ];

    /**
     * Names of the scripts folder of an HSF object: LP_XMLConverter (libpart2hsf) writes "scripts"; copies renamed by
     * hand are read as well (only for viewing — the converter itself needs "scripts" to compile them back).
     */
    public const array HSF_SCRIPT_DIRS = ['scripts', 'Scripts', 'scripte', 'Scripte', 'skripte', 'Skripte'];

    private const array PICTURES = ['png', 'jpg', 'jpeg', 'gif'];

    /** @param \Closure(string, bool): void|null $log line, is error */
    public function __construct(private readonly ObjectStore $store, private readonly ?\Closure $log = null)
    {
    }

    /**
     * Library parts below $root, by lower-case name: every form found.
     *
     * @param list<string> $exclude
     * @return array<string, list<array{kind: string, path: string, name: string, folder: string}>>
     */
    public static function scan(string $root, array $exclude = []): array
    {
        $root = rtrim($root, '/');
        $found = [];
        $add = function (string $kind, string $path, string $name, string $folder) use (&$found): void {
            $found[mb_strtolower($name)][] = ['kind' => $kind, 'path' => $path, 'name' => $name, 'folder' => $folder === '.' ? '' : $folder];
        };
        foreach (self::files($root, $exclude) as $rel => $file) {
            $base = basename($rel);
            $dir = dirname($rel);
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if ($base === ObjectStore::PARAMETERS_FILE && self::hasScript("$root/$dir")) {
                $add('source', dirname($file), basename($dir === '.' ? $root : $dir), dirname($dir));
            } elseif ($base === 'libpartdata.xml' && self::hsfScriptsDir("$root/$dir") !== null) {
                $add('hsf', dirname($file), basename($dir === '.' ? $root : $dir), dirname($dir));
            } elseif ($ext === 'xml' && !in_array($base, ['Parameters.xml', 'paramlist.xml', 'libpartdata.xml', 'libpartdocs.xml', 'ancestry.xml', 'calledmacros.xml', 'GDLPict.xml', 'Picture.xml'], true)
                && str_contains((string) file_get_contents($file, length: 1024), '<Symbol')) {
                $name = pathinfo($base, PATHINFO_FILENAME);
                // 05_library_xml layout: <Name>/<Name>.xml — the folder <Name> is not a library folder
                $add('xml', $file, $name, basename($dir) === $name ? dirname($dir) : $dir);
            } elseif ($ext === 'gsm') {
                $add('gsm', $file, pathinfo($base, PATHINFO_FILENAME), $dir);
            } elseif ($ext === 'zip') {
                $add('zip', $file, pathinfo($base, PATHINFO_FILENAME), $dir);
            }
        }
        // a .zip counts only where no .gsm of the same name lies next to it (selfGDL downloads)
        foreach ($found as $key => $list) {
            $hasGsm = array_filter($list, fn ($c) => $c['kind'] === 'gsm') !== [];
            $found[$key] = array_values(array_map(fn ($c) => $c['kind'] === 'zip' ? ['kind' => 'gsm'] + $c : $c, array_filter($list, fn ($c) => $c['kind'] !== 'zip' || !$hasGsm)));
        }

        return $found;
    }

    /**
     * Stamp of every file below $root (path, time, size) — changes when anything is saved, added or removed.
     *
     * @param list<string> $exclude
     */
    public static function stamp(string $root, array $exclude = []): string
    {
        $h = hash_init('md5');
        foreach (self::files(rtrim($root, '/'), $exclude) as $rel => $file) {
            hash_update($h, $rel . ':' . (int) @filemtime($file) . ':' . (int) @filesize($file) . "\n");
        }

        return hash_final($h);
    }

    /**
     * @param list<string> $exclude
     * @return array{objects: int, updated: int, removed: int, images: int, texts: int, problems: int}
     */
    public function import(string $root, string $library, string $title, bool $openSource = false, array $exclude = []): array
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            throw new \InvalidArgumentException("Quellordner nicht gefunden: $root");
        }
        $this->store->saveLibrary($library, $title, $root, $openSource);
        $converter = self::hasConverter();
        $tmp = sys_get_temp_dir() . '/gdlweb-src-' . bin2hex(random_bytes(4));
        $keep = [];
        $updated = 0;
        $problems = 0;
        try {
            foreach (self::scan($root, $exclude) as $forms) {
                usort($forms, fn ($a, $b) => self::KINDS[$a['kind']] <=> self::KINDS[$b['kind']] ?: strcmp($a['path'], $b['path']));
                if (!$converter) {
                    $forms = array_values(array_filter($forms, fn ($c) => $c['kind'] !== 'gsm'));
                }
                if ($forms === []) {
                    continue;
                }
                $best = $forms[0];
                $name = $best['name'];
                $id = $library . '--' . ObjectStore::slug($name);
                if (isset($keep[$id])) {
                    $this->log("  ✗ $name: Name doppelt (gleiche Kennung $id) – übersprungen", true);
                    $problems++;
                    continue;
                }
                $same = array_filter($forms, fn ($c) => $c['kind'] === $best['kind']);
                if (count($same) > 1) {
                    $this->log(sprintf('  · %s: %d× als %s gefunden, genommen: %s', $name, count($same), $best['kind'], substr($best['path'], strlen($root) + 1)), true);
                }
                $keep[$id] = true;
                $stamp = self::objectStamp($best);
                if (($this->store->meta($id)['stamp'] ?? null) === $stamp) {
                    continue;
                }
                try {
                    $this->importOne($best, $forms, $id, $library, $stamp, "$tmp/" . count($keep));
                    $updated++;
                } catch (Throwable $e) {
                    unset($keep[$id]);
                    $this->log("  ✗ $name ({$best['kind']}): " . $e->getMessage(), true);
                    $problems++;
                }
            }
        } finally {
            if (is_dir($tmp)) {
                exec('rm -rf ' . escapeshellarg($tmp));
            }
        }

        $removed = 0;
        foreach ($this->store->list() as $o) {
            if ($o['library'] === $library && !isset($keep[$o['id']])) {
                $this->store->remove($o['id']);
                $this->log("  – entfernt: {$o['name']}", false);
                $removed++;
            }
        }

        return [
            'objects' => count($keep), 'updated' => $updated, 'removed' => $removed,
            'images' => $this->store->importLibraryImages($library, $root),
            'texts' => $this->store->importLibraryTexts($library, $root),
            'problems' => $problems,
        ];
    }

    /**
     * @param array{kind: string, path: string, name: string, folder: string} $c
     * @param list<array{kind: string, path: string, name: string, folder: string}> $forms all forms of the name
     */
    private function importOne(array $c, array $forms, string $id, string $library, string $stamp, string $tmp): void
    {
        $info = null; // placeable, ancestry, wallOpening as the form itself tells
        $gsm = null;
        switch ($c['kind']) {
            case 'source':
                $source = $c['path'];
                if (!is_file("$source/" . ObjectStore::SCRIPT_FILES['master'])) {
                    $source = self::copySource($source, $tmp);
                }
                break;
            case 'hsf':
                $source = self::fromHsf($c['path'], $tmp);
                $info = self::hsfInfo($c['path']);
                break;
            case 'xml':
                $info = GsmConverter::fromXml($c['path'], $tmp);
                self::xmlPictures($c['path'], $tmp);
                $source = $tmp;
                break;
            default: // gsm / zip
                $gsm = str_ends_with(strtolower($c['path']), '.zip') ? self::unzipGsm($c['path'], "$tmp-zip") : $c['path'];
                $info = GsmConverter::toSource($gsm, $tmp);
                $source = $tmp;
        }
        // placeable and subtype: from the form itself, else from an XML / HSF of the same name, else the folder
        if ($info === null) {
            foreach ($forms as $f) {
                if ($f['kind'] === 'xml' || $f['kind'] === 'hsf') {
                    $info = $f['kind'] === 'xml' ? self::xmlInfo($f['path']) : self::hsfInfo($f['path']);
                    break;
                }
            }
        }
        $info ??= ['placeable' => preg_match('#(^|/)makros?(/|$)#i', $c['folder']) !== 1, 'ancestry' => [], 'wallOpening' => false];
        $this->store->import($source, $id, [
            'library' => $library, 'gsm' => $c['name'], 'placeable' => $info['placeable'], 'ancestry' => $info['ancestry'],
            'wallOpening' => $info['wallOpening'], 'folder' => $c['folder'], 'form' => $c['kind'], 'stamp' => $stamp,
        ]);
        // a source folder has no drawn 2D symbol: from the library XML or HSF of the same name
        if ($c['kind'] === 'source') {
            foreach ($forms as $f) {
                $text = match ($f['kind']) { 'xml' => (string) file_get_contents($f['path']), 'hsf' => (string) @file_get_contents($f['path'] . '/binaries/fragment2.xml'), default => '' };
                if ($text !== '' && $this->store->saveSymbol($id, $text)) {
                    break;
                }
            }
        }
        if ($gsm !== null) {
            try {
                $this->store->importEmbeddedFromGsm($id, $gsm);
            } catch (Throwable) {
                // pictures are optional; the scripts are in
            }
        }
        $this->log(sprintf('  %s %-40s %s', $info['placeable'] ? '●' : '○', $c['name'], $c['kind'] . ($c['folder'] !== '' ? "  [{$c['folder']}]" : '')), false);
    }

    /** @param array{kind: string, path: string} $c */
    private static function objectStamp(array $c): string
    {
        $files = is_dir($c['path']) ? self::files($c['path'], []) : [basename($c['path']) => $c['path']];
        $h = hash_init('md5');
        hash_update($h, self::STAMP_VERSION . ':' . $c['kind'] . ':' . $c['path'] . "\n");
        foreach ($files as $rel => $file) {
            hash_update($h, $rel . ':' . (int) @filemtime($file) . ':' . (int) @filesize($file) . "\n");
        }

        return hash_final($h);
    }

    /**
     * Files below $root, sorted, by relative path; hidden names and $exclude left out.
     *
     * @param list<string> $exclude
     * @return array<string, string>
     */
    private static function files(string $root, array $exclude): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $len = strlen($root) + 1;
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            function (\SplFileInfo $f) use ($len, $exclude): bool {
                if (str_starts_with($f->getFilename(), '.')) {
                    return false;
                }
                $rel = substr($f->getPathname(), $len);
                foreach ($exclude as $p) {
                    if (fnmatch($p, $f->getFilename()) || fnmatch($p, $rel)) {
                        return false;
                    }
                }

                return true;
            },
        );
        $out = [];
        foreach (new \RecursiveIteratorIterator($filter) as $f) {
            $out[substr($f->getPathname(), $len)] = $f->getPathname();
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    private static function hasScript(string $dir): bool
    {
        foreach (['master', '2d', '3d'] as $k) {
            if (is_file("$dir/" . ObjectStore::SCRIPT_FILES[$k])) {
                return true;
            }
        }

        return false;
    }

    private static function hasConverter(): bool
    {
        try {
            GsmConverter::converter();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Source folder without a master script: a copy with an empty one (the store needs it). */
    private static function copySource(string $dir, string $tmp): string
    {
        self::mkdir($tmp);
        foreach (glob("$dir/*") ?: [] as $f) {
            if (is_file($f)) {
                copy($f, "$tmp/" . basename($f));
            }
        }
        file_put_contents("$tmp/" . ObjectStore::SCRIPT_FILES['master'], '');

        return $tmp;
    }

    /** Scripts folder of an HSF object (one of HSF_SCRIPT_DIRS), null if there is none. */
    public static function hsfScriptsDir(string $dir): ?string
    {
        foreach (self::HSF_SCRIPT_DIRS as $name) {
            if (is_dir("$dir/$name")) {
                return "$dir/$name";
            }
        }

        return null;
    }

    /** HSF folder → source folder: scripts renamed, paramlist.xml as Parameters.xml, embedded pictures with index. */
    public static function fromHsf(string $hsf, string $tmp): string
    {
        self::mkdir($tmp);
        $scripts = self::hsfScriptsDir($hsf) ?? "$hsf/scripts";
        foreach (self::HSF_SCRIPTS as $short => $file) {
            file_put_contents("$tmp/$file", self::stripBom((string) @file_get_contents("$scripts/$short.gdl")));
        }
        $params = is_file("$hsf/paramlist.xml") ? self::stripBom((string) file_get_contents("$hsf/paramlist.xml")) : '<ParamSection><Parameters/></ParamSection>';
        file_put_contents("$tmp/" . ObjectStore::PARAMETERS_FILE, $params);
        $drawing = Symbol2D::extract((string) @file_get_contents("$hsf/binaries/fragment2.xml"));
        if ($drawing !== null) {
            file_put_contents("$tmp/" . Symbol2D::FILE, $drawing);
        }
        $data = (string) @file_get_contents("$hsf/libpartdata.xml");
        preg_match_all('#<(?:GDLPict|Picture)\b[^>]*>#', $data, $m);
        $entries = [];
        foreach ($m[0] as $tag) {
            if (preg_match('/\bSubIdent="(\d+)"/', $tag, $si) === 1 && preg_match('/\bName="([^"]+)"/', $tag, $nm) === 1) {
                $entries[$si[1]] ??= "$hsf/images/" . basename(html_entity_decode($nm[1]));
            }
        }
        self::writePictures($entries, $tmp);

        return $tmp;
    }

    /** Pictures of a library-part XML (<GDLPict|Picture SubIdent path>), next to the XML or one folder up. */
    private static function xmlPictures(string $xml, string $tmp): void
    {
        preg_match_all('#<(?:GDLPict|Picture)\b[^>]*>#', (string) file_get_contents($xml), $m);
        $entries = [];
        foreach ($m[0] as $tag) {
            if (preg_match('/\bSubIdent="(\d+)"/', $tag, $si) !== 1 || preg_match('/\bpath="([^"]+)"/', $tag, $p) !== 1) {
                continue;
            }
            $path = html_entity_decode($p[1]);
            if (str_contains($path, '..')) {
                continue;
            }
            foreach ([dirname($xml), dirname($xml, 2)] as $base) {
                if (is_file("$base/$path")) {
                    $entries[$si[1]] ??= "$base/$path";
                    break;
                }
            }
        }
        self::writePictures($entries, $tmp);
    }

    /**
     * Copy embedded pictures (index → file) next to the source and list them in Picture.xml, the way the store
     * reads them; TIFF becomes PNG with macOS "sips" where available.
     *
     * @param array<string, string> $entries
     */
    private static function writePictures(array $entries, string $tmp): void
    {
        $list = '';
        foreach ($entries as $index => $file) {
            if (!is_file($file)) {
                continue;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $name = "Picture_$index";
            if (in_array($ext, self::PICTURES, true)) {
                copy($file, "$tmp/$name.$ext");
            } elseif (in_array($ext, ['tif', 'tiff'], true) && is_executable('/usr/bin/sips')) {
                exec('/usr/bin/sips -s format png ' . escapeshellarg($file) . ' --out ' . escapeshellarg("$tmp/$name.png") . ' 2>/dev/null', $o, $code);
                if ($code !== 0) {
                    continue;
                }
                $ext = 'png';
            } else {
                continue;
            }
            $list .= "  <Picture SubIdent=\"$index\" path=\"$name.$ext\"/>\n";
        }
        if ($list !== '') {
            file_put_contents("$tmp/Picture.xml", "<Pictures>\n$list</Pictures>\n");
        }
    }

    /** @return array{placeable: bool, ancestry: list<string>, wallOpening: bool} */
    private static function hsfInfo(string $hsf): array
    {
        $data = (string) @file_get_contents("$hsf/libpartdata.xml");
        $ancestry = preg_match_all('/[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}/i', (string) @file_get_contents("$hsf/ancestry.xml"), $g) ? array_map('strtoupper', $g[0]) : [];

        return [
            'placeable' => preg_match('#<IsPlaceable>\s*false\s*</IsPlaceable>#i', $data) !== 1,
            'ancestry' => $ancestry,
            'wallOpening' => in_array(GsmConverter::WINDOW_DOOR_GUID, $ancestry, true),
        ];
    }

    /** @return array{placeable: bool, ancestry: list<string>, wallOpening: bool} */
    private static function xmlInfo(string $xml): array
    {
        $text = (string) file_get_contents($xml);
        $ancestry = preg_match('#<Ancestry\b.*?</Ancestry>#s', $text, $am) === 1 && preg_match_all('#<MainGUID>([0-9A-F-]{36})</MainGUID>#i', $am[0], $gm)
            ? array_map('strtoupper', $gm[1]) : [];

        return [
            'placeable' => preg_match('/<Symbol\b[^>]*\bIsPlaceable="false"/', $text) !== 1,
            'ancestry' => $ancestry,
            'wallOpening' => in_array(GsmConverter::WINDOW_DOOR_GUID, $ancestry, true),
        ];
    }

    /** The .gsm inside a download archive. */
    private static function unzipGsm(string $zip, string $tmp): string
    {
        $za = new \ZipArchive();
        if ($za->open($zip) !== true) {
            throw new \RuntimeException('ZIP nicht lesbar');
        }
        self::mkdir($tmp);
        try {
            for ($i = 0; $i < $za->numFiles; $i++) {
                $entry = (string) $za->getNameIndex($i);
                if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'gsm' && !str_contains($entry, '..')) {
                    $target = "$tmp/" . basename($entry);
                    file_put_contents($target, (string) $za->getFromIndex($i));

                    return $target;
                }
            }
        } finally {
            $za->close();
        }

        throw new \RuntimeException('keine .gsm im ZIP');
    }

    private static function stripBom(string $s): string
    {
        return str_starts_with($s, "\u{FEFF}") ? substr($s, 3) : $s;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Ordner kann nicht angelegt werden: $dir");
        }
    }

    private function log(string $line, bool $error): void
    {
        if ($this->log !== null) {
            ($this->log)($line, $error);
        }
    }
}
