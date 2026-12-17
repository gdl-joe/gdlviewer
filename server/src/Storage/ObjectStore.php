<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use GdlWeb\Gdl\Geometry\Symbol2D;
use GdlWeb\Gdl\MacroLibrary;
use InvalidArgumentException;
use RuntimeException;

/**
 * Server-side storage for imported GDL objects.
 *
 * The storage root must live OUTSIDE the web root: object sources are never
 * delivered to the browser. Only the API reads them.
 *
 * Layout: <root>/<id>/{1-Master-Script.gdl, …, Parameters.xml, meta.json}
 *
 * Objects of one Archicad library (one project, see bin/import-library.php) share a
 * library id: <id> = <library>--<object>. Macros are resolved inside the library first.
 * Library data (title, UI pictures) lives in <root>/../libraries/<library>/.
 *
 * Not final: Dev\DevStore reads the same layout straight from 02_source (local live preview).
 */
class ObjectStore
{
    /** Script files as named in <gdl-root>/<project>/02_source/<object>/ */
    public const array SCRIPT_FILES = [
        'master'     => '1-Master-Script.gdl',
        'parameter'  => '2-Parameter-Script.gdl',
        '2d'         => '3-2D-Script.gdl',
        '3d'         => '4-3D-Script.gdl',
        'ui'         => '5-Interface-Script.gdl',
        'properties' => '6-Properties-Script.gdl',
        'forward'    => '7-Forward-Script.gdl',
        'backward'   => '8-Backward-Script.gdl',
    ];

    public const string PARAMETERS_FILE = 'Parameters.xml';

    /** Made preview picture, relative to the object folder (never part of a source). */
    public const string GENERATED_PREVIEW = 'images/preview.png';

    private const string ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,127}$/';

    /** @var list<array<string, mixed>>|null all meta records (per request) */
    protected ?array $metas = null;

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Copy an object source folder into the store.
     *
     * @return array<string, mixed> meta data of the imported object
     */
    public function import(string $sourceDir, ?string $id = null, array $extra = []): array
    {
        $sourceDir = rtrim($sourceDir, '/');
        if (!is_dir($sourceDir)) {
            throw new InvalidArgumentException("Quellordner nicht gefunden: $sourceDir");
        }
        foreach ([self::SCRIPT_FILES['master'], self::PARAMETERS_FILE] as $required) {
            if (!is_file("$sourceDir/$required")) {
                throw new InvalidArgumentException("Pflichtdatei fehlt: $required");
            }
        }

        $id ??= self::slug(basename($sourceDir));
        $this->assertId($id);

        $target = $this->path($id);
        if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
            throw new RuntimeException("Zielordner kann nicht angelegt werden: $target");
        }

        $files = [];
        foreach ([...array_values(self::SCRIPT_FILES), self::PARAMETERS_FILE] as $file) {
            if (is_file("$sourceDir/$file")) {
                if (!copy("$sourceDir/$file", "$target/$file")) {
                    throw new RuntimeException("Kopieren fehlgeschlagen: $file");
                }
                $files[] = $file;
            }
        }

        // drawn 2D symbol (FRAGMENT2, parts without 2D script): next to the source when the importer found one
        if (is_file("$sourceDir/" . Symbol2D::FILE)) {
            copy("$sourceDir/" . Symbol2D::FILE, "$target/" . Symbol2D::FILE);
        } elseif (is_file("$target/" . Symbol2D::FILE)) {
            unlink("$target/" . Symbol2D::FILE);
        }
        $embedded = $this->importEmbeddedImages($target, $sourceDir);

        $meta = [
            'id'       => $id,
            'name'     => basename($sourceDir),
            'source'   => $sourceDir,
            'files'    => $files,
            'imported' => date('c'),
        ] + ($embedded > 0 ? ['embeddedImages' => $embedded] : []) + $extra;
        file_put_contents("$target/meta.json", json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->metas = null;

        return $meta;
    }

    /**
     * Pictures embedded in the library part, addressed by index in GDL (UI_PICT 12, …; 0 = preview):
     * GDLPict.xml / Picture.xml of the source list index (SubIdent) and file; the files were extracted
     * to <project>/03_bitmaps/<object>/ (projects in the GDLnucleus layout) or lie next to the source.
     * Stored as <id>/images/<hash>.<ext> with the index as key in images.json.
     */
    private function importEmbeddedImages(string $target, string $sourceDir): int
    {
        $entries = self::embeddedImageEntries($sourceDir);
        if ($entries === []) {
            return 0;
        }
        $dir = "$target/images";
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Bildordner kann nicht angelegt werden: $dir");
        }
        $map = is_file("$dir/images.json") ? (json_decode((string) file_get_contents("$dir/images.json"), true) ?: []) : [];
        $count = 0;
        foreach (array_keys($entries) as $index) {
            $file = self::embeddedImageFile($sourceDir, (string) $index, $entries);
            if ($file !== null) {
                $safe = substr(md5("embedded:$index"), 0, 16) . '.' . strtolower(pathinfo($file, PATHINFO_EXTENSION));
                copy($file, "$dir/$safe");
                $map[(string) $index] = $safe;
                $count++;
            }
        }
        file_put_contents("$dir/images.json", json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $count;
    }

    /** @return array<string, string> index → path of the picture file as GDLPict.xml / Picture.xml of the source list it */
    protected static function embeddedImageEntries(string $sourceDir): array
    {
        $entries = [];
        foreach (['GDLPict.xml', 'Picture.xml'] as $xml) {
            if (is_file("$sourceDir/$xml")) {
                preg_match_all('#<(?:GDLPict|Picture)\b[^>]*\bSubIdent="(\d+)"[^>]*\bpath="([^"]+)"#', (string) file_get_contents("$sourceDir/$xml"), $m, PREG_SET_ORDER);
                foreach ($m as [, $index, $path]) {
                    $entries[$index] ??= html_entity_decode($path);
                }
            }
        }

        return $entries;
    }

    /**
     * File of an embedded picture: next to the source or in <project>/03_bitmaps(/<object>); PNG/JPG/GIF only,
     * never a path with "..".
     *
     * @param array<string, string>|null $entries embeddedImageEntries() when already read
     */
    protected static function embeddedImageFile(string $sourceDir, string $index, ?array $entries = null): ?string
    {
        $path = ($entries ?? self::embeddedImageEntries($sourceDir))[$index] ?? null;
        if ($path === null || str_contains($path, '..')) {
            return null;
        }
        $name = basename($sourceDir);
        $project = preg_replace('#/02_source/.*$#', '', $sourceDir);
        foreach (array_unique([$sourceDir, dirname($sourceDir), "$project/03_bitmaps/$name", "$project/03_bitmaps"]) as $base) {
            $file = "$base/$path";
            if (is_file($file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif'], true)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Drawn 2D symbol of an imported object, from its library-part XML or HSF (Symbol2D::extract); nothing when
     * the text holds no drawing.
     */
    public function saveSymbol(string $id, string $text): bool
    {
        $this->assertId($id);
        $xml = Symbol2D::extract($text);
        if ($xml === null || !is_dir($this->path($id))) {
            return false;
        }
        file_put_contents($this->path($id) . '/' . Symbol2D::FILE, $xml);

        return true;
    }

    /** Record a library (title shown in the object selection). */
    /** @param bool $openSource the scripts are public anyway (e.g. selfGDL): the viewer may show messages with line numbers */
    public function saveLibrary(string $library, string $title, string $source, bool $openSource = false): void
    {
        $this->assertId($library);
        $dir = $this->libraryPath($library);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Bibliotheksordner kann nicht angelegt werden: $dir");
        }
        file_put_contents("$dir/library.json", json_encode(['id' => $library, 'title' => $title, 'source' => $source, 'openSource' => $openSource, 'imported' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** State of the automatic update of a library (Storage\LibrarySync): stamp of its sources, last report. */
    public function libraryState(string $library): array
    {
        $this->assertId($library);
        $state = json_decode((string) @file_get_contents($this->libraryPath($library) . '/sync.json'), true);

        return is_array($state) ? $state : [];
    }

    /** @param array<string, mixed> $state */
    public function saveLibraryState(string $library, array $state): void
    {
        $this->assertId($library);
        $dir = $this->libraryPath($library);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("Bibliotheksordner kann nicht angelegt werden: $dir");
        }
        file_put_contents("$dir/sync.json", json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** library.json of a library (id, title, source, openSource), null if it was never imported. */
    public function libraryInfo(string $library): ?array
    {
        if (preg_match(self::ID_PATTERN, $library) !== 1) {
            return null;
        }
        $info = json_decode((string) @file_get_contents($this->libraryPath($library) . '/library.json'), true);

        return is_array($info) ? $info : null;
    }

    /** Ids of all imported libraries (folders below libraries/ with a library.json). */
    public function libraryIds(): array
    {
        $ids = array_map(fn ($f) => basename(dirname($f)), glob(dirname($this->root) . '/libraries/*/library.json') ?: []);

        return array_values(array_filter($ids, fn ($id) => preg_match(self::ID_PATTERN, $id) === 1));
    }

    /** Remove a library with all its objects (admin: collection deleted). */
    public function removeLibrary(string $library): void
    {
        $this->assertId($library);
        foreach ($this->metas() as $meta) {
            if (($meta['library'] ?? null) === $library) {
                $this->remove((string) $meta['id']);
            }
        }
        $dir = $this->libraryPath($library);
        if (is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
        $this->metas = null;
    }

    /** Library marked as open source (see saveLibrary): messages may name script lines. */
    public function isOpenSource(string $id): bool
    {
        $library = $this->meta($id)['library'] ?? null;
        if (!is_string($library) || preg_match(self::ID_PATTERN, $library) !== 1) {
            return false;
        }
        $info = @json_decode((string) @file_get_contents($this->libraryPath($library) . '/library.json'), true);

        return is_array($info) && ($info['openSource'] ?? false) === true;
    }

    /** Remove an imported object (e.g. no longer part of its library). */
    public function remove(string $id): void
    {
        if (!$this->has($id)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->path($id), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->path($id));
        $this->metas = null;
    }

    /**
     * Changes whenever an object is imported (meta.json is written last) or removed (folder) —
     * part of the result cache key. Includes the folder, so two stores never share answers.
     */
    public function fingerprint(): string
    {
        $max = (int) @filemtime($this->root);
        foreach (glob($this->root . '/*/meta.json') ?: [] as $f) {
            $max = max($max, (int) @filemtime($f));
        }

        return $this->root . ':' . $max;
    }

    /** @return list<array<string, mixed>> */
    protected function metas(): array
    {
        if ($this->metas === null) {
            $this->metas = [];
            foreach (glob($this->root . '/*/meta.json') ?: [] as $metaFile) {
                $meta = json_decode((string) file_get_contents($metaFile), true);
                if (is_array($meta) && isset($meta['id'], $meta['name'])) {
                    $this->metas[] = $meta;
                }
            }
        }

        return $this->metas;
    }

    /** @return array<string, mixed>|null */
    public function meta(string $id): ?array
    {
        foreach ($this->metas() as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }

        return null;
    }

    /**
     * Library parts CALL can reach from this object: all imported parts, those of the
     * object's own library taking precedence over same-named parts of other libraries.
     */
    public function macros(string $id): MacroLibrary
    {
        $library = $this->meta($id)['library'] ?? null;
        // a package (.libpack) names the packages it depends on (LibrarySync): their macros come before all others
        $rank = [];
        if ($library !== null) {
            foreach (array_values(array_filter((array) ($this->libraryState($library)['dependsOn'] ?? []), 'is_string')) as $i => $dep) {
                $rank[$dep] ??= $i;
            }
        }
        $dirs = [];
        $own = [];
        $deps = [];
        foreach ($this->metas() as $m) {
            $name = (string) ($m['gsm'] ?? $m['name']);
            $lib = $m['library'] ?? null;
            if ($library !== null && $lib === $library) {
                $own[$name] = $this->path((string) $m['id']);
            } elseif ($lib !== null && isset($rank[$lib])) {
                if (!isset($deps[$name]) || $rank[$lib] < $deps[$name][0]) {
                    $deps[$name] = [$rank[$lib], $this->path((string) $m['id'])];
                }
            } else {
                $dirs[$name] ??= $this->path((string) $m['id']);
            }
        }

        return new MacroLibrary($own + array_map(fn ($d) => $d[1], $deps) + $dirs, $library === null ? [] : $this->libraryTexts($library));
    }

    /**
     * Translations for an object (ObjectTexts): those of its library, then of the packages it depends on.
     *
     * @return array{script: array<string, string>, params: array<string, string>, files: array<string, string>}
     */
    public function texts(string $id): array
    {
        $library = $this->meta($id)['library'] ?? null;
        if ($library === null) {
            return ['script' => [], 'params' => [], 'files' => []];
        }

        return ObjectTexts::forLibraries([$library, ...array_values(array_filter((array) ($this->libraryState($library)['dependsOn'] ?? []), 'is_string'))]);
    }

    /** Text files of a library that OPEN("TEXT", name, "MODE=RO, LIBRARY") may read. */
    public const array TEXT_EXTENSIONS = ['txt', 'csv', 'tsv', 'dat'];

    /**
     * Copy the text files of a library (01_gsms/<library>, TEXT_EXTENSIONS) into <library>/texts/ — read-only data
     * for the TEXT add-on (e.g. a macro list as .txt). Never served by the API.
     *
     * @return int number of files
     */
    public function importLibraryTexts(string $library, string $dir): int
    {
        $this->assertId($library);
        $target = $this->libraryPath($library) . '/texts';
        if (is_dir($target)) {
            array_map('unlink', glob("$target/*") ?: []);
        }
        if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
            throw new RuntimeException("Textordner kann nicht angelegt werden: $target");
        }
        $map = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $base = mb_strtolower($file->getFilename());
            if (isset($map[$base]) || !in_array(strtolower($file->getExtension()), self::TEXT_EXTENSIONS, true) || $file->getSize() > 2_000_000) {
                continue;
            }
            $safe = substr(md5($base), 0, 16) . '.txt';
            copy($file->getPathname(), "$target/$safe");
            $map[$base] = $safe;
        }
        file_put_contents("$target/texts.json", json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return count($map);
    }

    /** @return array<string, string> lower-case file name → stored file */
    protected function libraryTexts(string $library): array
    {
        $dir = $this->libraryPath($library) . '/texts';
        $map = is_file("$dir/texts.json") ? json_decode((string) file_get_contents("$dir/texts.json"), true) : null;

        return is_array($map) ? array_map(fn ($f) => "$dir/" . basename((string) $f), $map) : [];
    }

    /**
     * Public list of objects (no source paths, no file names): id, name (= GSM name),
     * library id and title, placeable (macros that are not placeable are not offered),
     * folder inside the library (tree view) and whether a preview picture (index 0) exists.
     *
     * @return list<array{id: string, name: string, library: ?string, libraryTitle: ?string, placeable: bool, folder: string, preview: bool}>
     */
    public function list(): array
    {
        $titles = [];
        $out = [];
        foreach ($this->metas() as $meta) {
            $lib = isset($meta['library']) ? (string) $meta['library'] : null;
            if ($lib !== null && !array_key_exists($lib, $titles)) {
                $info = is_file($this->libraryPath($lib) . '/library.json') ? json_decode((string) file_get_contents($this->libraryPath($lib) . '/library.json'), true) : null;
                $titles[$lib] = ObjectTexts::title($lib, is_array($info) ? (string) ($info['title'] ?? $lib) : $lib);
            }
            $out[] = [
                'id' => (string) $meta['id'],
                'name' => (string) ($meta['gsm'] ?? $meta['name']),
                'library' => $lib,
                'libraryTitle' => $lib === null ? null : $titles[$lib],
                'placeable' => (bool) ($meta['placeable'] ?? true),
                'folder' => self::folderOf($meta),
                'preview' => $this->hasPreview((string) $meta['id']),
            ];
        }
        usort($out, fn (array $a, array $b): int => strcmp((string) $a['libraryTitle'], (string) $b['libraryTitle']) ?: strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Folder of the object inside its library, as in the Archicad library: the subfolders below 02_source
     * ("Makros/Main 27"), empty for objects in the root or converted from a GSM (no folder known).
     *
     * @param array<string, mixed> $meta
     */
    protected static function folderOf(array $meta): string
    {
        if (isset($meta['folder'])) {
            return (string) $meta['folder'];
        }
        $source = (string) ($meta['source'] ?? '');
        $pos = strrpos($source, '/02_source/');
        if ($pos === false) {
            return '';
        }
        $folder = dirname(substr($source, $pos + strlen('/02_source/')));
        // macOS file names may come decomposed (u + combining diaeresis)
        $folder = str_replace(["a\u{0308}", "o\u{0308}", "u\u{0308}", "A\u{0308}", "O\u{0308}", "U\u{0308}"], ['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü'], $folder);

        return $folder === '.' ? '' : $folder;
    }

    /**
     * Preview picture of the object: the embedded picture with index 0 (as in the Archicad library), else one made
     * by client/scripts/make-previews.mjs (images/preview.png).
     */
    protected function hasPreview(string $id): bool
    {
        $map = json_decode((string) @file_get_contents($this->path($id) . '/images/images.json'), true);

        return (is_array($map) && isset($map[0])) || is_file($this->path($id) . '/' . self::GENERATED_PREVIEW);
    }

    /** @return array{0: string, 1: string}|null the preview picture (see hasPreview) and its MIME type */
    public function previewImage(string $id): ?array
    {
        $own = $this->has($id) ? $this->image($id, '0') : null;
        if ($own !== null) {
            return $own;
        }
        $made = $this->path($id) . '/' . self::GENERATED_PREVIEW;

        return $this->has($id) && is_file($made) ? [$made, 'image/png'] : null;
    }

    /**
     * Copy UI pictures (library images) into <id>/images/. PNG/JPG/GIF are copied,
     * TIFF is converted to PNG with macOS "sips" when available.
     *
     * @return int number of images
     */
    public function importImages(string $id, string $dir): int
    {
        $this->assertId($id);

        return $this->copyImages($dir, $this->path($id) . '/images');
    }

    /** Number of pictures embedded in the object (numeric keys of images.json). */
    public function embeddedImageCount(string $id): int
    {
        $this->assertId($id);
        $file = $this->path($id) . '/images/images.json';
        $map = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        return count(array_filter(array_keys($map), fn ($k) => is_int($k) || ctype_digit((string) $k)));
    }

    /**
     * Embedded pictures from an original GSM (same library part, e.g. from Archicad's own library when a project's
     * copy was saved without them — AC_Wido, 2026-10-09): HSF conversion, GDLPict_<n>.tif → PNG (sips), stored like
     * importEmbeddedImages under the index n; indices the object already has are kept.
     */
    public function importEmbeddedFromGsm(string $id, string $gsm): int
    {
        $this->assertId($id);
        $tmp = sys_get_temp_dir() . '/gdlweb-hsf-' . bin2hex(random_bytes(6));
        try {
            GsmConverter::toHsf($gsm, $tmp);
            $data = simplexml_load_file("$tmp/libpartdata.xml", options: LIBXML_NONET);
            $dir = $this->path($id) . '/images';
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException("Bildordner kann nicht angelegt werden: $dir");
            }
            $map = is_file("$dir/images.json") ? (json_decode((string) file_get_contents("$dir/images.json"), true) ?: []) : [];
            $count = 0;
            foreach ($data === false ? [] : ($data->xpath('//GDLPict') ?: []) as $p) {
                $index = (string) $p['SubIdent'];
                $file = "$tmp/images/" . basename((string) $p['Name']);
                // only what is missing: pictures of the project's own copy stay
                if (!ctype_digit($index) || !is_file($file) || isset($map[$index])) {
                    continue;
                }
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $safe = substr(md5("embedded:$index"), 0, 16);
                if (in_array($ext, ['tif', 'tiff'], true)) {
                    if (!is_executable('/usr/bin/sips')) {
                        continue;
                    }
                    exec('/usr/bin/sips -s format png ' . escapeshellarg($file) . ' --out ' . escapeshellarg("$dir/$safe.png") . ' 2>/dev/null', $o, $code);
                    if ($code !== 0) {
                        continue;
                    }
                    $safe .= '.png';
                } elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'gif'], true)) {
                    $safe .= ".$ext";
                    copy($file, "$dir/$safe");
                } else {
                    continue;
                }
                $map[$index] = $safe;
                $count++;
            }
            file_put_contents("$dir/images.json", json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }

        return $count;
    }

    /** UI pictures of a whole library (01_gsms/<library>), shared by its objects and macros. */
    public function importLibraryImages(string $library, string $dir): int
    {
        $this->assertId($library);

        return $this->copyImages($dir, $this->libraryPath($library) . '/images');
    }

    private function copyImages(string $dir, string $target): int
    {
        if (is_dir($target)) {
            array_map('unlink', glob("$target/*") ?: []);
        }
        if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
            throw new RuntimeException("Bildordner kann nicht angelegt werden: $target");
        }
        $map = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $ext = strtolower($file->getExtension());
            $base = mb_strtolower(pathinfo($file->getFilename(), PATHINFO_FILENAME));
            if (isset($map[$base])) {
                continue;
            }
            $safe = substr(md5($base), 0, 16);
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif'], true)) {
                copy($file->getPathname(), "$target/$safe.$ext");
                $map[$base] = "$safe.$ext";
            } elseif (in_array($ext, ['tif', 'tiff'], true) && is_executable('/usr/bin/sips')) {
                exec('/usr/bin/sips -s format png ' . escapeshellarg($file->getPathname()) . ' --out ' . escapeshellarg("$target/$safe.png") . ' 2>/dev/null', $o, $code);
                if ($code === 0) {
                    $map[$base] = "$safe.png";
                }
            }
        }
        file_put_contents("$target/images.json", json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return count($map);
    }

    /** @return array{0: string, 1: string}|null path and MIME type of a UI picture (by name, without extension) */
    public function image(string $id, string $name): ?array
    {
        if (!$this->has($id)) {
            return null;
        }
        // "@<macro>/<index>": picture embedded in a macro of the same library (see PictureRef)
        if (preg_match('#^@([^/]+)/(\d+)$#', $name, $mm) === 1) {
            $macro = $this->macroId($id, $mm[1]);

            return $macro === null ? null : $this->image($macro, $mm[2]);
        }
        $key = mb_strtolower(preg_replace('/\.(png|jpe?g|gif|tiff?)$/i', '', $name) ?? '');
        $dirs = [$this->path($id) . '/images'];
        $library = $this->meta($id)['library'] ?? null;
        if (is_string($library) && preg_match(self::ID_PATTERN, $library) === 1) {
            $dirs[] = $this->libraryPath($library) . '/images';
        }
        foreach ($dirs as $dir) {
            $map = is_file("$dir/images.json") ? json_decode((string) file_get_contents("$dir/images.json"), true) : [];
            $file = is_array($map) ? ($map[$key] ?? null) : null;
            if ($file !== null && preg_match('/^[a-f0-9]{16}\.(png|jpe?g|gif)$/', $file) === 1) {
                $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'][pathinfo($file, PATHINFO_EXTENSION)];

                return ["$dir/$file", $mime];
            }
        }

        return null;
    }

    /** Object id of a macro (by GSM name) — preferably from the library of $id. */
    private function macroId(string $id, string $macro): ?string
    {
        $library = $this->meta($id)['library'] ?? null;
        $hit = null;
        foreach ($this->metas() as $m) {
            if (mb_strtolower((string) ($m['gsm'] ?? $m['name'])) !== mb_strtolower($macro)) {
                continue;
            }
            if (($m['library'] ?? null) === $library) {
                return (string) $m['id'];
            }
            $hit ??= (string) $m['id'];
        }

        return $hit;
    }

    public function has(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && is_file($this->path($id) . '/meta.json');
    }

    /** Script source by type key (see SCRIPT_FILES); empty string if the object has no such script. */
    public function script(string $id, string $type): string
    {
        $this->assertId($id);
        $file = self::SCRIPT_FILES[$type] ?? throw new InvalidArgumentException("Unbekannter Skripttyp: $type");
        $path = $this->path($id) . '/' . $file;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public function parametersXml(string $id): string
    {
        $this->assertId($id);
        $path = $this->path($id) . '/' . self::PARAMETERS_FILE;
        if (!is_file($path)) {
            throw new RuntimeException("Parameters.xml fehlt für Objekt $id");
        }

        return (string) file_get_contents($path);
    }

    public static function slug(string $name): string
    {
        // German umlauts transliterated, composed or decomposed (macOS file names: u + U+0308) — "Türöffnung" →
        // "tueroeffnung" instead of "tu-ro-ffnung"; no intl extension needed
        $name = strtr(str_replace(["a\u{0308}", "o\u{0308}", "u\u{0308}", "A\u{0308}", "O\u{0308}", "U\u{0308}"], ['ae', 'oe', 'ue', 'Ae', 'Oe', 'Ue'], $name),
            ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name));

        return trim($slug, '-');
    }

    protected function path(string $id): string
    {
        return $this->root . '/' . $id;
    }

    protected function libraryPath(string $library): string
    {
        return dirname($this->root) . '/libraries/' . $library;
    }

    private function assertId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException("Ungültige Objekt-ID: $id");
        }
    }
}
