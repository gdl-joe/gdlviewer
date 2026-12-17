<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use InvalidArgumentException;
use RuntimeException;

/**
 * The admin's collections: one subfolder per collection below the main folder (Settings::library(), default
 * server/bibliothek). A collection is a library of the store with the same id — so the libraries of the upload
 * package (selfgdl …) are collections too and keep their object ids.
 *
 *   <main>/<id>/ordner.json   title, visible for visitors, openSource (written by the admin page, or by hand)
 *   <main>/<id>/…             sources as the FolderImporter reads them: 02_source folders, HSF, library-part XML
 *
 * A folder with sources is the collection's content: LibrarySync imports it (and replaces what the package
 * brought). A folder with only ordner.json just holds the settings of a library from the package. The main
 * folder belongs to the admin: it is not part of the upload package and an update never deletes it.
 *
 * Which folders are collections (collections()): a main folder that is a project (.project) or holds objects
 * itself (object folders, library-part XML, GSM — e.g. a 02_source) is one collection; else every subfolder with
 * content, except names beginning with "_" or "." (_intern, _gesichert …); a .project subfolder is read as a
 * project. With $settingsDir (desktop app: the main folder is the user's own and only read) the settings live
 * there as <id>.json instead of ordner.json in the folder.
 */
final class LibraryFolders
{
    public const string SETTINGS = 'ordner.json';

    /** What may be uploaded: scripts, parameter/library-part XML and pictures — no GSM (no converter online). */
    public const array EXTENSIONS = ['gdl', 'xml', 'png', 'jpg', 'jpeg', 'gif', 'txt'];

    public const int MAX_FILE = 5_000_000;
    public const int MAX_REQUEST = 20_000_000;

    private const string ID = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    public function __construct(private readonly string $root, private readonly ObjectStore $store, private readonly ?string $settingsDir = null)
    {
    }

    /**
     * The collections below a main folder.
     *
     * @return array<string, string> id => folder
     */
    public static function collections(string $root): array
    {
        $root = rtrim($root, '/\\');
        if ($root === '' || !is_dir($root)) {
            return [];
        }
        if (ProjectImporter::isProject($root) || self::holdsObjects($root)) {
            return [self::idOf(basename($root)) => $root];
        }
        $out = [];
        foreach (glob("$root/*", GLOB_ONLYDIR) ?: [] as $d) {
            $name = basename($d);
            if (!str_starts_with($name, '.') && !str_starts_with($name, '_') && self::hasContent($d)) {
                $out[self::idOf($name)] ??= $d;
            }
        }
        // library containers (.lcf) and packages (.libpack, from Archicad 28) beside them: each one a collection,
        // unpacked by LibrarySync
        foreach (scandir($root) ?: [] as $f) {
            if (in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['lcf', 'libpack'], true) && !str_starts_with($f, '.') && !str_starts_with($f, '_') && is_file("$root/$f")) {
                $out[self::idOf(pathinfo($f, PATHINFO_FILENAME))] ??= "$root/$f";
            }
        }

        return $out;
    }

    /** Settings file of a collection: <settingsDir>/<id>.json, else ordner.json in its folder. */
    public static function settingsFile(string $root, string $id, ?string $settingsDir, ?string $dir = null): string
    {
        if ($settingsDir !== null) {
            return rtrim($settingsDir, '/\\') . "/$id.json";
        }
        // a library container (.lcf, .libpack) cannot hold ordner.json: next to it as <id>.ordner.json
        return $dir !== null && is_file($dir) ? dirname($dir) . "/$id." . self::SETTINGS : ($dir ?? rtrim($root, '/\\') . "/$id") . '/' . self::SETTINGS;
    }

    /** @return array<string, mixed> contents of a settings file (empty when missing or broken) */
    public static function readSettings(string $file): array
    {
        $s = json_decode((string) @file_get_contents($file), true);

        return is_array($s) ? $s : [];
    }

    /** Objects right inside the folder: object folders (source, HSF), library-part XML or GSM files. */
    private static function holdsObjects(string $dir): bool
    {
        foreach (glob("$dir/*", GLOB_ONLYDIR) ?: [] as $d) {
            if (is_file("$d/" . ObjectStore::SCRIPT_FILES['master']) || is_file("$d/libpartdata.xml")) {
                return true;
            }
        }
        foreach (scandir($dir) ?: [] as $f) {
            $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            if ($ext === 'gsm' || ($ext === 'xml' && str_contains((string) @file_get_contents("$dir/$f", length: 2000), '<Symbol'))) {
                return true;
            }
        }

        return false;
    }

    private static function hasContent(string $dir): bool
    {
        foreach (scandir($dir) ?: [] as $f) {
            if (!str_starts_with($f, '.') && $f !== self::SETTINGS) {
                return true;
            }
        }

        return false;
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * All collections: libraries of the store and folders of the main folder.
     *
     * @return list<array{id: string, title: string, visible: bool, openSource: bool, own: bool, objects: int}>
     *     own = the folder holds sources (content managed here), objects = placeable objects in the store
     */
    public function list(): array
    {
        $counts = [];
        foreach ($this->store->list() as $o) {
            if ($o['placeable'] && $o['library'] !== null) {
                $counts[$o['library']] = ($counts[$o['library']] ?? 0) + 1;
            }
        }
        $collections = self::collections($this->root);
        // packages read only because a .libpack collection needs their macros (LibrarySync) are no collections
        $ids = [...array_filter($this->store->libraryIds(), fn ($id) => isset($collections[$id]) || ($this->store->libraryState($id)['dependency'] ?? false) !== true),
            ...array_keys($collections)];
        // admin page online: also new, still empty collections
        if ($this->settingsDir === null && array_keys($collections) !== [self::idOf(basename($this->root))]) {
            foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (!str_starts_with(basename($dir), '.') && !str_starts_with(basename($dir), '_')) {
                    $ids[] = self::idOf(basename($dir));
                }
            }
        }
        $out = [];
        foreach (array_unique(array_filter($ids, fn ($id) => preg_match(self::ID, $id) === 1)) as $id) {
            $s = $this->settings($id);
            $out[] = ['id' => $id, 'title' => $s['title'], 'visible' => $s['visible'], 'openSource' => $s['openSource'],
                'own' => $this->hasSources($id), 'objects' => $counts[$id] ?? 0];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['title'], $b['title']));

        return $out;
    }

    /** Ids of the collections visitors may choose. */
    public function visibleIds(): array
    {
        return array_column(array_filter($this->list(), fn ($f) => $f['visible']), 'id');
    }

    /**
     * Settings of a collection: ordner.json, else the title of the imported library or the folder name; visible by default.
     *
     * @return array{title: string, visible: bool, openSource: bool}
     */
    public function settings(string $id): array
    {
        $dir = $this->dir($id);
        $s = $dir !== null || $this->settingsDir !== null ? self::readSettings(self::settingsFile($this->root, $id, $this->settingsDir, $dir)) : [];
        $info = $this->store->libraryInfo($id);
        $title = is_string($s['title'] ?? null) && trim($s['title']) !== '' ? trim($s['title'])
            : (string) ($info['title'] ?? ($dir !== null ? basename($dir) : $id));

        return ['title' => ObjectTexts::title($id, $title), 'visible' => ($s['visible'] ?? true) !== false,
            'openSource' => ($s['openSource'] ?? ($info['openSource'] ?? false)) === true];
    }

    /** New collection from a title: id = slug, numbered when taken. */
    public function create(string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 80) {
            throw new InvalidArgumentException('Name fehlt oder ist zu lang (höchstens 80 Zeichen)');
        }
        $base = substr(ObjectStore::slug($title), 0, 56) ?: 'sammlung';
        $taken = array_column($this->list(), 'id');
        $id = $base;
        for ($n = 2; in_array($id, $taken, true); $n++) {
            $id = "$base-$n";
        }
        $this->save($id, ['title' => $title, 'visible' => true, 'openSource' => false]);

        return $id;
    }

    /** @param array{title?: string, visible?: bool, openSource?: bool} $changes */
    public function save(string $id, array $changes): void
    {
        $this->assertId($id);
        $s = array_merge($this->settings($id), array_intersect_key($changes, ['title' => 1, 'visible' => 1, 'openSource' => 1]));
        $s = ['title' => mb_substr(trim((string) $s['title']), 0, 80), 'visible' => (bool) $s['visible'], 'openSource' => (bool) $s['openSource']];
        $file = self::settingsFile($this->root, $id, $this->settingsDir, $this->dir($id));
        self::mkdir(dirname($file));
        file_put_contents($file, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Delete a collection with its folder and its objects — only one whose content is managed here (own). */
    public function delete(string $id): void
    {
        $this->assertId($id);
        $dir = $this->dir($id);
        if ($this->isPackaged($id)) {
            throw new InvalidArgumentException('Diese Sammlung kommt mit dem Programmpaket und lässt sich hier nur ausblenden');
        }
        if ($dir !== null) {
            self::remove($dir);
        }
        if ($this->store->libraryInfo($id) !== null) {
            $this->store->removeLibrary($id);
        }
    }

    /**
     * Write uploaded files into a collection: relative paths (as in the chosen folder or the ZIP), base64 contents.
     * Only EXTENSIONS, nothing outside the collection folder, no hidden files.
     *
     * @param list<array{path?: mixed, data?: mixed}> $files
     * @return array{written: int, skipped: list<string>}
     */
    public function upload(string $id, array $files): array
    {
        $this->assertId($id);
        if ($this->isPackaged($id)) {
            // the first sources in its folder would replace the package's objects with the next import
            throw new InvalidArgumentException('Diese Sammlung kommt mit dem Programmpaket – Objekte bitte in eine eigene Sammlung hochladen');
        }
        $dir = $this->dir($id) ?? "$this->root/$id";
        $written = 0;
        $skipped = [];
        $total = 0;
        $put = function (string $path, string $data) use ($dir, &$written, &$skipped, &$total): void {
            $clean = self::cleanPath($path);
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($clean === null || basename($clean) === self::SETTINGS || !in_array($ext, self::EXTENSIONS, true)) {
                $skipped[] = $path;
                return;
            }
            if (strlen($data) > self::MAX_FILE || ($total += strlen($data)) > self::MAX_REQUEST) {
                throw new InvalidArgumentException('Dateien zu groß (je Datei 5 MB, je Sendung 20 MB)');
            }
            self::mkdir(dirname("$dir/$clean"));
            file_put_contents("$dir/$clean", $data);
            $written++;
        };
        foreach ($files as $f) {
            $path = (string) ($f['path'] ?? '');
            $data = base64_decode((string) ($f['data'] ?? ''), true);
            if ($data === false) {
                $skipped[] = $path;
                continue;
            }
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'zip') {
                $this->unzip($data, $put, $skipped);
                continue;
            }
            $put($path, $data);
        }
        if ($written > 0 && !is_file("$dir/" . self::SETTINGS)) {
            $this->save($id, []);
        }

        return ['written' => $written, 'skipped' => $skipped];
    }

    /**
     * Delete the source of one object of an own collection (its folder, HSF folder or XML file); the next
     * import removes it from the store.
     */
    public function deleteObject(string $id, string $objectId): void
    {
        $this->assertId($id);
        $meta = $this->store->meta($objectId);
        $dir = $this->dir($id);
        $source = is_string($meta['source'] ?? null) ? realpath($meta['source']) : false;
        $base = $dir !== null ? realpath($dir) : false;
        if ($meta === null || ($meta['library'] ?? null) !== $id || $source === false || $base === false || !str_starts_with($source, $base . DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Objekt gehört nicht zu dieser Sammlung');
        }
        is_dir($source) ? self::remove($source) : unlink($source);
    }

    /** Folder of a collection: <main>/<id>, or a folder made by FTP whose name becomes that id. */
    public function dir(string $id): ?string
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $known = self::collections($this->root)[$id] ?? null;
        if ($known !== null) {
            return $known;
        }
        // the real folder names (macOS file systems ignore case: "treppen" would open "Treppen" under the wrong name)
        $match = null;
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (basename($d) === $id) {
                return $d;
            }
            if ($match === null && self::idOf(basename($d)) === $id) {
                $match = $d;
            }
        }

        return $match;
    }

    /** A library of the upload package (imported elsewhere, no sources here). */
    public function isPackaged(string $id): bool
    {
        $info = $this->store->libraryInfo($id);

        return $info !== null && !$this->hasSources($id) && !str_starts_with((string) ($info['source'] ?? ''), $this->root . '/');
    }

    /** The folder holds anything besides ordner.json (sources to import). */
    public function hasSources(string $id): bool
    {
        $dir = $this->dir($id);

        return $dir !== null && (is_file($dir) || self::hasContent($dir));
    }

    /** Id of a folder name: "Türen und Tore" → "tueren-und-tore", "mein-objekt.project" → "mein-objekt". */
    public static function idOf(string $folder): string
    {
        return substr(ObjectStore::slug((string) preg_replace('/\.project$/i', '', $folder)), 0, 64);
    }

    /** @param \Closure(string, string): void $put */
    private function unzip(string $data, \Closure $put, array &$skipped): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('ZIP wird auf diesem Server nicht unterstützt – bitte den Ordner wählen');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'gdlweb-zip');
        file_put_contents($tmp, $data);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new InvalidArgumentException('ZIP-Datei ist beschädigt');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if ($name === '' || str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/')) {
                    continue;
                }
                if (($stat['size'] ?? 0) > self::MAX_FILE) {
                    throw new InvalidArgumentException("Datei im ZIP zu groß: $name");
                }
                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    $skipped[] = $name;
                } else {
                    $put($name, $content);
                }
            }
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /** Relative path without "..", absolute parts or hidden names; null if unusable. */
    private static function cleanPath(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..' || str_starts_with($p, '.') || mb_strlen($p) > 120 || preg_match('/[\x00-\x1f]/', $p) === 1) {
                return null;
            }
            $parts[] = $p;
        }

        return $parts === [] || count($parts) > 12 ? null : implode('/', $parts);
    }

    private function assertId(string $id): void
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new InvalidArgumentException('Ungültige Sammlung');
        }
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Ordner kann nicht angelegt werden');
        }
    }

    /** recursive delete without shell (exec is often disabled on shared hosting) */
    private static function remove(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
