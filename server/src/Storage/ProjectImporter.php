<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use Throwable;

/**
 * Import a whole Archicad library in the project layout (01_gsms/<library> + 02_source, optional
 * 05_library_xml, 03_bitmaps) into the store: every object that is compiled into 01_gsms/<library>/.
 *
 * - The GSM files in 01_gsms are the truth: only what is compiled there is imported.
 *   Source for 01_gsms/<lib>/<sub>/<Name>.gsm: 02_source/<sub>/<Name>, else 02_source/<Name>,
 *   else the only folder <Name> below 02_source (several candidates → error); no source at all →
 *   the GSM is converted with the LP_XMLConverter (only readable, i.e. not password-protected GSM).
 *   Older projects with source/ and library_xml/ instead of 02_source/ and 05_library_xml/ work too.
 * - Placeable comes from 05_library_xml/<Name>/<Name>.xml (IsPlaceable); without that file
 *   a "Makros" folder in the GSM path counts as not placeable.
 * - Doors/windows (subtype "Window Door" in the ancestry) are marked: their 3D is shown upright.
 * - Folder in the selection = the folder of the GSM inside 01_gsms/<library> (as in Archicad's library).
 * - UI pictures: all images below 01_gsms/<library>/ (shared by the library's objects).
 * - Objects of the library that are no longer in 01_gsms are removed from the storage.
 * - $pictures: embedded pictures an object lacks come from the GSM of the same name below that folder
 *   (e.g. Archicad's library extracted with "LP_XMLConverter extractcontainer"; AC_Wido macros were saved without)
 */
final class ProjectImporter
{
    /** @param \Closure(string, bool): void|null $log line, is error */
    public function __construct(private readonly ObjectStore $store, private readonly ?\Closure $log = null)
    {
    }

    /** A project folder this importer can read. */
    public static function isProject(string $dir): bool
    {
        return is_dir("$dir/01_gsms") && (is_dir("$dir/02_source") || is_dir("$dir/source"));
    }

    /**
     * The library folder below 01_gsms, else null. Only folders holding compiled library parts count (01_gsms also
     * keeps parameter-set pictures or add-on ZIPs next to the library); of several, the one named like the project
     * (Fenster.project → 01_gsms/Fenster). A single folder counts even without GSM (new project).
     */
    public static function libraryFolder(string $project): ?string
    {
        $project = rtrim($project, '/');
        $libDirs = array_values(array_filter(glob("$project/01_gsms/*") ?: [], 'is_dir'));
        if (count($libDirs) <= 1) {
            return $libDirs[0] ?? null;
        }
        $withGsm = array_values(array_filter($libDirs, self::holdsGsm(...)));
        if (count($withGsm) === 1) {
            return $withGsm[0];
        }
        $name = mb_strtolower((string) preg_replace('/\.project$/i', '', basename($project)));
        foreach ($withGsm as $dir) {
            if (mb_strtolower(basename($dir)) === $name) {
                return $dir;
            }
        }

        return null;
    }

    /** A folder with at least one .gsm anywhere below it. */
    private static function holdsGsm(string $dir): bool
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (strtolower($f->getExtension()) === 'gsm') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{objects: int, images: int, texts: int, pictures: int, problems: int}
     */
    public function import(string $project, string $library, string $title, ?string $pictures = null, bool $openSource = false): array
    {
        $project = rtrim($project, '/');
        // project layout: 02_source / 05_library_xml, older projects: source / library_xml
        $srcDir = is_dir("$project/02_source") ? "$project/02_source" : "$project/source";
        $xmlDir = is_dir("$project/05_library_xml") ? "$project/05_library_xml" : "$project/library_xml";
        if (!self::isProject($project)) {
            throw new \InvalidArgumentException("Kein Projektordner (01_gsms + 02_source): $project");
        }
        $libDir = self::libraryFolder($project);
        if ($libDir === null) {
            throw new \InvalidArgumentException('Erwartet genau einen Bibliotheksordner in 01_gsms: ' . $project);
        }

        $originals = []; // lower-case GSM name → path ($pictures)
        if ($pictures !== null && is_dir($pictures)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pictures, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (strtolower($f->getExtension()) === 'gsm') {
                    $originals[mb_strtolower($f->getBasename('.gsm'))] ??= $f->getPathname();
                }
            }
        }
        $this->store->saveLibrary($library, $title, $project, $openSource);
        $imported = [];
        $problems = 0;
        $pictureCount = 0;
        $converted = [];
        $tmp = sys_get_temp_dir() . '/gdlweb-lib-' . bin2hex(random_bytes(4));
        $gsms = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($libDir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (strtolower($f->getExtension()) === 'gsm') {
                $gsms[] = $f->getPathname();
            }
        }
        sort($gsms);
        try {
            foreach ($gsms as $gsm) {
                $name = basename($gsm, '.gsm');
                $sub = trim(substr(dirname($gsm), strlen($libDir)), '/');
                $source = null;
                foreach ([$sub === '' ? null : "$srcDir/$sub/$name", "$srcDir/$name"] as $try) {
                    if ($try !== null && is_file("$try/" . ObjectStore::SCRIPT_FILES['master'])) {
                        $source = $try;
                        break;
                    }
                }
                if ($source === null) {
                    $found = $this->candidates($srcDir, $name);
                    if (count($found) === 1) {
                        $source = $found[0];
                    } elseif ($found === []) {
                        // only compiled: convert the GSM (LP_XMLConverter); a password protected GSM: its library XML
                        try {
                            $source = "$tmp/" . count($converted) . "/$name";
                            try {
                                $converted[$name] = GsmConverter::toSource($gsm, $source);
                            } catch (Throwable $e) {
                                if (!is_file("$xmlDir/$name/$name.xml")) {
                                    throw $e;
                                }
                                $converted[$name] = GsmConverter::fromXml("$xmlDir/$name/$name.xml", $source) + ['fromXml' => true];
                                $this->log("  · $name: GSM nicht lesbar, Skripte aus der Library-XML", true);
                            }
                        } catch (Throwable $e) {
                            $this->log("  ✗ $name: keine Quelle, GSM nicht lesbar – " . $e->getMessage(), true);
                            $problems++;
                            continue;
                        }
                    } else {
                        $this->log(sprintf('  ✗ %s: mehrere Quellen: %s', $name, implode(', ', $found)), true);
                        $problems++;
                        continue;
                    }
                }

                $xml = "$xmlDir/$name/$name.xml";
                $head = is_file($xml) ? (string) file_get_contents($xml, length: 4096) : '';
                // subtype chain: Archicad draws doors and windows in the wall's system (z out of the wall);
                // the section follows the scripts, so the whole file is read (seen at line 54 002 of 1.8 MB)
                $ancestry = is_file($xml) && preg_match('#<Ancestry\b.*?</Ancestry>#s', (string) file_get_contents($xml), $am) === 1
                    ? (preg_match_all('#<MainGUID>([0-9A-F-]{36})</MainGUID>#i', $am[0], $gm) ? array_map('strtoupper', $gm[1]) : [])
                    : [];
                $wallOpening = in_array(GsmConverter::WINDOW_DOOR_GUID, $ancestry, true);
                if (isset($converted[$name])) {
                    $placeable = $converted[$name]['placeable'];
                    $ancestry = $converted[$name]['ancestry'];
                    $wallOpening = $converted[$name]['wallOpening'];
                    $why = !empty($converted[$name]['fromXml']) ? 'Library-XML' : 'GSM';
                } elseif (preg_match('/IsPlaceable="(true|false)"/', $head, $m) === 1) {
                    $placeable = $m[1] === 'true';
                    $why = 'Library-XML';
                } else {
                    $placeable = preg_match('#(^|/)makros?(/|$)#i', $sub) !== 1;
                    $why = 'Ordner (keine Library-XML)';
                }

                $id = $library . '--' . ObjectStore::slug($name);
                try {
                    $this->store->import($source, $id, ['library' => $library, 'gsm' => $name, 'placeable' => $placeable, 'ancestry' => $ancestry, 'wallOpening' => $wallOpening, 'folder' => $sub]);
                } catch (Throwable $e) {
                    $this->log("  ✗ $name: " . $e->getMessage(), true);
                    $problems++;
                    continue;
                }
                $imported[$id] = true;
                // drawn 2D symbol: 02_source has none, the library XML has it (converted parts brought their own)
                if (!isset($converted[$name]) && is_file($xml)) {
                    $this->store->saveSymbol($id, (string) file_get_contents($xml));
                }
                if (isset($originals[mb_strtolower($name)])) {
                    try {
                        $n = $this->store->importEmbeddedFromGsm($id, $originals[mb_strtolower($name)]);
                        if ($n > 0) {
                            $this->log("  + $name: $n eingebettete Bilder aus " . basename($originals[mb_strtolower($name)]), true);
                            $pictureCount += $n;
                        }
                    } catch (Throwable $e) {
                        $this->log("  ✗ $name: Bilder aus dem Bilderordner nicht lesbar – " . $e->getMessage(), true);
                    }
                }
                $this->log(sprintf('  %s %-40s %s  (platzierbar laut %s)%s', $placeable ? '●' : '○', $name,
                    isset($converted[$name]) ? (!empty($converted[$name]['fromXml']) ? '(aus Library-XML)' : '(aus GSM umgewandelt)') : substr($source, strlen("$srcDir/")),
                    $why, $wallOpening ? '  [Tür/Fenster]' : ''), false);
            }
        } finally {
            if (is_dir($tmp)) {
                exec('rm -rf ' . escapeshellarg($tmp));
            }
        }

        // objects of this library that are no longer compiled
        foreach ($this->store->list() as $o) {
            if ($o['library'] === $library && !isset($imported[$o['id']])) {
                $this->store->remove($o['id']);
                $this->log("  – entfernt: {$o['name']}", false);
            }
        }

        return [
            'objects' => count($imported),
            'images' => $this->store->importLibraryImages($library, $libDir),
            'texts' => $this->store->importLibraryTexts($library, $libDir),
            'pictures' => $pictureCount,
            'problems' => $problems,
        ];
    }

    /** @return list<string> source folders named $name below 02_source */
    private function candidates(string $srcDir, string $name): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if ($f->isDir() && $f->getFilename() === $name && is_file($f->getPathname() . '/' . ObjectStore::SCRIPT_FILES['master'])) {
                $out[] = $f->getPathname();
            }
        }

        return $out;
    }

    private function log(string $line, bool $error): void
    {
        if ($this->log !== null) {
            ($this->log)($line, $error);
        }
    }
}
