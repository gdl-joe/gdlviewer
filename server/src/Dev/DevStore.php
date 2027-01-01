<?php

declare(strict_types=1);

namespace GdlWeb\Dev;

use GdlWeb\Storage\FolderImporter;
use GdlWeb\Storage\ObjectStore;

/**
 * Local live preview: the objects of one <gdl-root> project, read straight from 02_source
 * (no import, no compiling). Ids are dev--<object>; all objects of the project form one library,
 * so CALL finds the project's macros. UI pictures come from 01_gsms (converted once into a cache).
 * A folder without 02_source (a shared library, e.g. straight from libpart2hsf) is read the same way: all object
 * folders below it, up to four levels deep, form the library.
 *
 * Two layouts of 02_source/<object>/ (or 02_source/<group>/<object>/): source folders (1-Master-Script.gdl …,
 * Parameters.xml) and HSF folders (libpart2hsf: libpartdata.xml, paramlist.xml, scripts/1d.gdl …). An HSF
 * object is read through a mirror in the source layout (cache, renewed when the HSF changes); line numbers
 * stay the same, messages still point to the HSF files (dirs = the real folders).
 *
 * Only for the local development server (see public/api.php, GDLWEB_DEV_ROOT).
 */
final class DevStore extends ObjectStore
{
    private const string WINDOW_DOOR_GUID = 'F6AE9687-2BC7-4D47-88C9-8F793E1DE2D6';

    /** @var array<string, string> id → source folder */
    private array $dirs = [];

    /** @var list<array<string, mixed>> */
    private array $metaList = [];

    /** @var array<string, string> id → folder read (the source folder, or the mirror of an HSF folder) */
    private array $readDirs = [];

    private string $library;

    private readonly string $project;

    public function __construct(string $project, private readonly string $cache)
    {
        parent::__construct("$cache/objects");
        $this->project = $project = self::slash($project);
        $name = (string) preg_replace('/\.project$/', '', basename($project));
        $this->library = 'dev-' . self::slug($name);
        // a name twice (old copies next to Makros/): the source in the same folder as the compiled GSM in 01_gsms
        // wins (a dictionary macro in Makros/, the stray copy in 02_source lacked new keys),
        // else the newest one
        $src = self::sourceDir($project);
        $gsmPlace = [];
        foreach (array_map(self::slash(...), glob("$project/01_gsms/*", GLOB_ONLYDIR) ?: []) as $lib) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (strtolower($f->getExtension()) === 'gsm') {
                    $gsmPlace[$f->getBasename('.' . $f->getExtension())] = trim(substr(self::slash($f->getPath()), strlen($lib)), '/');
                }
            }
        }
        $found = [];
        foreach (self::objectDirs($project) as $dir) {
            $gsm = basename($dir);
            $place = trim(substr(dirname($dir), strlen($src)), '/');
            if (!isset($found[$gsm])) {
                $found[$gsm] = $dir;
                continue;
            }
            $old = $found[$gsm];
            $oldPlace = trim(substr(dirname($old), strlen($src)), '/');
            $want = $gsmPlace[$gsm] ?? null;
            if ($want !== null && ($place === $want) !== ($oldPlace === $want)) {
                if ($place === $want) {
                    $found[$gsm] = $dir;
                }
                continue;
            }
            if (self::newestChange($dir) > self::newestChange($old)) {
                $found[$gsm] = $dir;
            }
        }
        foreach ($found as $gsm => $dir) {
            $id = 'dev--' . self::slug((string) $gsm);
            $xml = "$project/05_library_xml/$gsm/$gsm.xml";
            $head = self::isHsf($dir)
                ? (string) @file_get_contents("$dir/libpartdata.xml", length: 65536) . (string) @file_get_contents("$dir/ancestry.xml")
                : (is_file($xml) ? (string) file_get_contents($xml, length: 65536) : '');
            $placeable = preg_match('#IsPlaceable(?:="|>\s*)(true|false)#', $head, $m) === 1
                ? $m[1] === 'true'
                : preg_match('#/makros?/#i', substr($dir, strlen($src))) !== 1;
            $this->dirs[$id] = $dir;
            $this->metaList[] = [
                'id' => $id, 'name' => (string) $gsm, 'gsm' => (string) $gsm, 'library' => $this->library, 'placeable' => $placeable,
                'folder' => trim(substr(dirname($dir), strlen($src)), '/'),
                'wallOpening' => str_contains($head, self::WINDOW_DOOR_GUID),
                'door' => str_contains($head, \GdlWeb\Service\ModelService::DOOR_GUID),
            ];
        }
        $this->prepareLibrary($name);
    }

    /** Newest saved source of the project (scripts, Parameters.xml) — saving changes the cache key. */
    public function fingerprint(): string
    {
        $max = 0;
        foreach ($this->dirs as $dir) {
            $max = max($max, self::newestChange($dir));
        }

        return $this->project . ':' . count($this->dirs) . ':' . $max;
    }

    /**
     * Path with "/" only and an upper-case drive letter. Windows: realpath, glob and the directory iterators answer
     * with "\\", VS Code writes "c:"; the live preview compares and cuts paths with "/" (PHP accepts "/" for every file access).
     */
    public static function slash(string $path, string $separator = DIRECTORY_SEPARATOR): string
    {
        if ($separator !== '\\') {
            return $path;
        }
        $path = str_replace('\\', '/', $path);

        return preg_match('#^[a-z]:(/|$)#', $path) === 1 ? ucfirst($path) : $path;
    }

    /** HSF folder (LP_XMLConverter libpart2hsf) instead of a source folder. */
    public static function isHsf(string $dir): bool
    {
        return is_file("$dir/libpartdata.xml") && FolderImporter::hsfScriptsDir($dir) !== null;
    }

    /** Folder of one library part in either layout. */
    public static function isObjectDir(string $dir): bool
    {
        return is_file("$dir/" . self::SCRIPT_FILES['master']) || self::isHsf($dir);
    }

    /** Folder that holds the object folders: <project>/02_source, or the folder itself when it has none. */
    public static function sourceDir(string $project): string
    {
        return is_dir("$project/02_source") ? "$project/02_source" : $project;
    }

    /**
     * Object folders of a project: 02_source/<object>/ and 02_source/<group>/<object>/. Without 02_source: every
     * object folder up to four levels below the folder — not inside another object, not inside a project with its own 02_source.
     *
     * @return list<string>
     */
    public static function objectDirs(string $project): array
    {
        $project = self::slash($project);
        if (is_dir("$project/02_source")) {
            return array_values(array_filter(array_map(self::slash(...), glob("$project/02_source/{*,*/*}", GLOB_BRACE | GLOB_ONLYDIR) ?: []), self::isObjectDir(...)));
        }
        $found = [];
        self::collect(self::slash($project), 1, $found);
        sort($found);

        return $found;
    }

    /** @param list<string> $found */
    private static function collect(string $dir, int $level, array &$found): void
    {
        foreach (array_map(self::slash(...), glob("$dir/*", GLOB_ONLYDIR) ?: []) as $sub) {
            if (basename($sub) === 'node_modules' || is_dir("$sub/02_source")) {
                continue;
            }
            if (self::isObjectDir($sub)) {
                $found[] = $sub;
            } elseif ($level < 4) {
                self::collect($sub, $level + 1, $found);
            }
        }
    }

    /**
     * Files whose saving changes the object: the scripts and the parameter list.
     *
     * @return list<string> relative to the object folder
     */
    public static function sourceFiles(string $dir): array
    {
        if (self::isHsf($dir)) {
            $scripts = basename((string) FolderImporter::hsfScriptsDir($dir));

            return [...array_map(fn (string $s) => "$scripts/$s.gdl", array_keys(FolderImporter::HSF_SCRIPTS)), 'paramlist.xml', 'libpartdata.xml'];
        }

        return [...array_values(self::SCRIPT_FILES), self::PARAMETERS_FILE];
    }

    /** Time of the newest saved source file of an object folder (0: none). */
    public static function newestChange(string $dir): int
    {
        $max = 0;
        foreach (self::sourceFiles($dir) as $f) {
            $max = max($max, (int) @filemtime("$dir/$f"));
        }

        return $max;
    }

    public function idOf(string $dir): ?string
    {
        $id = array_search(rtrim(self::slash($dir), '/'), $this->dirs, true);

        return $id === false ? null : (string) $id;
    }

    public function dirOf(string $id): ?string
    {
        return $this->dirs[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->dirs[$id]);
    }

    /**
     * The live preview reads the sources where they are: pictures embedded in a library part (UI_PICT 12, …) come
     * straight from its GDLPict.xml / Picture.xml (the import copies them into the object folder instead).
     */
    public function image(string $id, string $name): ?array
    {
        $hit = parent::image($id, $name);
        if ($hit !== null || preg_match('/^\d+$/', $name) !== 1 || !isset($this->dirs[$id])) {
            return $hit;
        }
        $file = self::embeddedImageFile($this->path($id), $name);
        if ($file === null) {
            return null;
        }
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'][strtolower(pathinfo($file, PATHINFO_EXTENSION))];

        return [$file, $mime];
    }

    protected function hasPreview(string $id): bool
    {
        return isset($this->dirs[$id]) && self::embeddedImageFile($this->path($id), '0') !== null;
    }

    protected function path(string $id): string
    {
        if (!isset($this->dirs[$id])) {
            return '/nonexistent';
        }

        return $this->readDirs[$id] ??= self::isHsf($this->dirs[$id]) ? $this->mirror($id, $this->dirs[$id]) : $this->dirs[$id];
    }

    /**
     * Source-layout copy of an HSF folder in the cache, made again when the HSF changed. Built next to it and
     * swapped in, so a request running at the same time never reads a half-written mirror.
     */
    private function mirror(string $id, string $hsf): string
    {
        $dir = "{$this->cache}/hsf/$id";
        $stamp = self::hsfStamp($hsf);
        if (@file_get_contents("$dir/.stamp") === $stamp) {
            return $dir;
        }
        $tmp = "$dir.tmp-" . bin2hex(random_bytes(4));
        FolderImporter::fromHsf($hsf, $tmp);
        file_put_contents("$tmp/.stamp", $stamp);
        $old = "$dir.old-" . bin2hex(random_bytes(4));
        if (is_dir($dir)) {
            @rename($dir, $old);
        }
        if (!@rename($tmp, $dir)) {
            self::removeDir($tmp); // another request was faster — its mirror is just as new
        }
        if (is_dir($old)) {
            self::removeDir($old);
        }

        return $dir;
    }

    /** Scripts, parameters, drawn symbol and embedded pictures of an HSF folder: newest date and count. */
    private static function hsfStamp(string $hsf): string
    {
        $max = max(self::newestChange($hsf), (int) @filemtime("$hsf/binaries/fragment2.xml"), (int) @filemtime("$hsf/images"));
        $count = 0;
        foreach (glob("$hsf/images/*") ?: [] as $f) {
            $max = max($max, (int) filemtime($f));
            $count++;
        }

        return "$max:$count";
    }

    private static function removeDir(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    protected function metas(): array
    {
        return $this->metaList;
    }

    /** Title for the selection; UI pictures from 01_gsms, refreshed when the library changed. */
    private function prepareLibrary(string $title): void
    {
        $this->saveLibrary($this->library, $title, $this->project);
        // the same library folder as the app (ProjectImporter): not just the first folder in 01_gsms
        $gsms = \GdlWeb\Storage\ProjectImporter::libraryFolder($this->project)
            ?? (glob($this->project . '/01_gsms/*', GLOB_ONLYDIR) ?: [null])[0];
        $stampFile = $this->libraryPath($this->library) . '/images.stamp';
        $stamp = $gsms !== null ? self::imagesStamp($gsms) : '';
        if ($gsms !== null && @file_get_contents($stampFile) !== $stamp) {
            $this->importLibraryImages($this->library, $gsms);
            $this->importLibraryTexts($this->library, $gsms);
            file_put_contents($stampFile, $stamp);
        }
    }

    /**
     * Newest date and count of the pictures, texts and folders anywhere in the library. The date of the library
     * folder alone missed pictures added to subfolders (Makros/Grafiken: new navigation pictures of a window object
     * only appeared after touching 01_gsms/<Lib>). Folder dates catch deletions and renames, the count catches a
     * replaced file with an older date. Compiled .gsm files do not count — a deploy must not reimport the pictures.
     */
    private static function imagesStamp(string $dir): string
    {
        $exts = ['png', 'jpg', 'jpeg', 'gif', 'tif', 'tiff', ...self::TEXT_EXTENSIONS];
        $max = (int) filemtime($dir);
        $count = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            if (!$f->isDir() && !in_array(strtolower($f->getExtension()), $exts, true)) {
                continue;
            }
            $max = max($max, (int) $f->getMTime());
            $count++;
        }

        return "$max:$count";
    }
}
