<?php

declare(strict_types=1);

namespace GdlWeb\Dev;

use GdlWeb\Storage\FolderImporter;
use GdlWeb\Storage\ObjectStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Standalone use in the browser: a folder chosen by the user (02_source layout or HSF) is sent
 * to the server, stored under a random token and read like the local live preview (DevStore).
 * Uploads are deleted after an hour. Only text sources and library pictures are accepted.
 *
 * Layout written: <root>/<token>/02_source/<object>/{1-Master-Script.gdl, …, Parameters.xml},
 * <token>/05_library_xml/<object>/<object>.xml (placeable, ancestry), <token>/01_gsms/upload/<pictures>.
 */
final class Upload
{
    public const int MAX_FILES = 600;
    public const int MAX_FILE = 2_000_000;
    public const int MAX_TOTAL = 10_000_000;
    public const int LIFETIME = 3600;
    private const int MAX_UPLOADS = 200;

    /** HSF scripts/<x>.gdl → 02_source file */
    private const array HSF_SCRIPTS = [
        '1d' => '1-Master-Script.gdl', 'vl' => '2-Parameter-Script.gdl', '2d' => '3-2D-Script.gdl', '3d' => '4-3D-Script.gdl',
        'ui' => '5-Interface-Script.gdl', 'pr' => '6-Properties-Script.gdl', 'fwm' => '7-Forward-Script.gdl', 'bwm' => '8-Backward-Script.gdl',
    ];

    private const array PICTURES = ['png', 'jpg', 'jpeg', 'gif'];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * @param list<array{path: string, data: string}> $files relative paths, base64 contents
     * @return array{token: string, objects: int}
     */
    public function store(array $files): array
    {
        if ($files === [] || count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('Keine oder zu viele Dateien (höchstens ' . self::MAX_FILES . ')');
        }
        $this->cleanup();
        if (count(glob($this->root . '/*', GLOB_ONLYDIR) ?: []) >= self::MAX_UPLOADS) {
            throw new RuntimeException('Der Server ist gerade ausgelastet – bitte später erneut versuchen');
        }

        // decode and sort into objects: folder of a 02_source script or of an HSF scripts/ folder
        $objects = []; // object folder (as uploaded) → [target file => content]
        $pictures = [];
        $total = 0;
        foreach ($files as $f) {
            $path = self::cleanPath((string) ($f['path'] ?? ''));
            $data = base64_decode((string) ($f['data'] ?? ''), true);
            if ($path === null || $data === false) {
                continue;
            }
            if (strlen($data) > self::MAX_FILE || ($total += strlen($data)) > self::MAX_TOTAL) {
                throw new InvalidArgumentException('Dateien zu groß (je Datei 2 MB, zusammen 10 MB)');
            }
            $name = basename($path);
            $dir = dirname($path);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($name, ObjectStore::SCRIPT_FILES, true) || $name === ObjectStore::PARAMETERS_FILE) {
                $objects[$dir][$name] = $data;
            } elseif ($ext === 'gdl' && in_array(basename($dir), FolderImporter::HSF_SCRIPT_DIRS, true) && isset(self::HSF_SCRIPTS[strtolower(pathinfo($name, PATHINFO_FILENAME))])) {
                $objects[dirname($dir)][self::HSF_SCRIPTS[strtolower(pathinfo($name, PATHINFO_FILENAME))]] = $data;
            } elseif ($name === 'paramlist.xml') {
                $objects[$dir][ObjectStore::PARAMETERS_FILE] = $data;
            } elseif ($name === 'libpartdata.xml' || $name === 'ancestry.xml') {
                $objects[$dir]["@$name"] = $data;
            } elseif (in_array($ext, self::PICTURES, true)) {
                $pictures[$name] = $data;
            }
        }
        $objects = array_filter($objects, fn (array $o): bool => isset($o[ObjectStore::SCRIPT_FILES['master']]) || isset($o[ObjectStore::SCRIPT_FILES['3d']]) || isset($o[ObjectStore::SCRIPT_FILES['2d']]));
        if ($objects === []) {
            throw new InvalidArgumentException('Keine GDL-Objekte gefunden (erwartet: 02_source-Ordner mit 1-Master-Script.gdl … oder HSF-Ordner mit scripts/ und paramlist.xml)');
        }

        $token = bin2hex(random_bytes(16));
        $base = "$this->root/$token";
        $used = [];
        foreach ($objects as $dir => $content) {
            $name = self::objectName($dir === '.' ? 'Objekt' : basename($dir));
            for ($n = 2; isset($used[strtolower($name)]); $n++) {
                $name = self::objectName(basename($dir)) . "_$n";
            }
            $used[strtolower($name)] = true;
            $target = "$base/02_source/$name";
            self::mkdir($target);
            foreach (ObjectStore::SCRIPT_FILES as $file) {
                file_put_contents("$target/$file", self::stripBom($content[$file] ?? ''));
            }
            file_put_contents("$target/" . ObjectStore::PARAMETERS_FILE, self::stripBom($content[ObjectStore::PARAMETERS_FILE] ?? '<ParamSection><Parameters/></ParamSection>'));
            // placeable and subtype for DevStore (HSF: libpartdata.xml / ancestry.xml)
            $placeable = preg_match('#<IsPlaceable>\s*false\s*</IsPlaceable>#i', $content['@libpartdata.xml'] ?? '') !== 1;
            self::mkdir("$base/05_library_xml/$name");
            file_put_contents("$base/05_library_xml/$name/$name.xml", sprintf(
                "<Symbol IsPlaceable=\"%s\">%s</Symbol>\n",
                $placeable ? 'true' : 'false',
                preg_match_all('/[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}/i', $content['@ancestry.xml'] ?? '', $g) ? implode(' ', $g[0]) : '',
            ));
        }
        self::mkdir("$base/01_gsms/upload");
        foreach ($pictures as $name => $data) {
            file_put_contents("$base/01_gsms/upload/" . preg_replace('/[^\w.\- ]/u', '_', $name), $data);
        }

        return ['token' => $token, 'objects' => count($objects)];
    }

    /** Folder of a valid, unexpired upload, or null. */
    public function project(string $token): ?string
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $dir = "$this->root/$token";

        return is_dir("$dir/02_source") && filemtime($dir) > time() - self::LIFETIME ? $dir : null;
    }

    private function cleanup(): void
    {
        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^[a-f0-9]{32}$/', basename($dir)) === 1 && filemtime($dir) < time() - self::LIFETIME) {
                self::remove($dir);
            }
        }
    }

    /** Relative path without "..", absolute parts or hidden folders; null if unusable. */
    private static function cleanPath(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..' || str_starts_with($p, '.') || mb_strlen($p) > 120) {
                return null;
            }
            $parts[] = $p;
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    private static function objectName(string $name): string
    {
        $name = trim((string) preg_replace('/[^\w\- ]/u', '_', $name));

        return $name === '' ? 'Objekt' : mb_substr($name, 0, 60);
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

    private static function stripBom(string $s): string
    {
        return str_starts_with($s, "\u{FEFF}") ? substr($s, 3) : $s;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Ablage nicht möglich');
        }
    }
}
