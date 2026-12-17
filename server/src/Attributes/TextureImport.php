<?php

declare(strict_types=1);

namespace GdlWeb\Attributes;

use RuntimeException;

/**
 * Texture images of the attribute table's surfaces, taken from an installed Archicad — nothing of Graphisoft is
 * shipped: the images stay on the computer where Archicad is installed (desktop app, own installation).
 *
 * Where they are: the surface catalogue of the Archicad library ("Oberflächenmaterialienkatalog 27.lcf",
 * "Surface Catalog 27.lcf"; from AC 28 also "Archicad Bibliothekspakete/Surface Catalog.libpack") and the object
 * library. Each container is unpacked with the converter of its own Archicad into a temporary folder (2–3 s),
 * the images matching a texture name of the table become JPEG ≤ 512 px <md5(name)[0..16]>.jpg in the textures
 * folder (the name the table refers to as textures/<file>), the temporary folder is deleted. The Archicad of the
 * table's version comes first, then the newer and older ones, until every texture is found.
 */
final class TextureImport
{
    public const int SIZE = 512;

    /** @param \Closure(string): void|null $log */
    public function __construct(private readonly string $outDir, private readonly ?\Closure $log = null)
    {
    }

    /** File name of a texture in the textures folder (as AttributeImporter/import-textures write it into the table). */
    public static function fileName(string $texture): string
    {
        return substr(md5($texture), 0, 16) . '.jpg';
    }

    /**
     * Containers with texture images of the installed Archicad versions, the one of $preferVersion first.
     *
     * @return list<array{version: int, container: string, kind: string, converter: string}>
     */
    public static function archicadSources(int $preferVersion = 27): array
    {
        $roots = glob('/Applications/Graphisoft/*', GLOB_ONLYDIR) ?: [];
        if (DIRECTORY_SEPARATOR === '\\') {
            foreach ([getenv('ProgramFiles') ?: 'C:\\Program Files', getenv('ProgramW6432') ?: ''] as $pf) {
                if ($pf !== '') {
                    array_push($roots, ...(glob(str_replace('\\', '/', $pf) . '/Graphisoft/*', GLOB_ONLYDIR) ?: []));
                }
            }
        }
        $out = [];
        foreach (array_unique($roots) as $root) {
            $converter = self::converterIn($root);
            if ($converter === null) {
                continue;
            }
            // "Archicad 27.app" (macOS) or the folder "Archicad 27" (Windows)
            $version = preg_match('/archicad (\d+)/i', "$converter $root", $m) === 1 ? (int) $m[1] : 0;
            $found = [
                ...(glob("$root/*/*{Oberfl,Surface}*.lcf", GLOB_BRACE) ?: []),
                ...(glob("$root/*/*{Objektbibliothek,Archicad Library,ARCHICAD Library}*.lcf", GLOB_BRACE) ?: []),
                ...(glob("$root/*/Surface Catalog*.libpack") ?: []),
            ];
            foreach (array_unique($found) as $c) {
                $out[] = ['version' => $version, 'container' => $c, 'kind' => str_ends_with(strtolower($c), '.libpack') ? 'libpack' : 'lcf', 'converter' => $converter];
            }
        }
        // the table's version first, then newer before older; within one version the surface catalogue first
        usort($out, fn ($a, $b) => [$a['version'] !== $preferVersion, -$a['version'], !preg_match('/Oberfl|Surface/i', basename($a['container']))]
            <=> [$b['version'] !== $preferVersion, -$b['version'], !preg_match('/Oberfl|Surface/i', basename($b['container']))]);

        return $out;
    }

    /**
     * Fetch the images of the table's textures that are not in the textures folder yet.
     *
     * @param list<string> $names texture names of the attribute table
     * @param list<array{version: int, container: string, kind: string, converter: string}>|null $sources default: archicadSources()
     * @return array{found: int, missing: list<string>, sources: list<string>}
     */
    public function import(array $names, ?array $sources = null): array
    {
        if (!is_dir($this->outDir) && !mkdir($this->outDir, 0755, true) && !is_dir($this->outDir)) {
            throw new RuntimeException("Texturordner kann nicht angelegt werden: $this->outDir");
        }
        $todo = [];
        foreach (array_unique($names) as $n) {
            if ($n !== '' && !is_file("$this->outDir/" . self::fileName($n))) {
                $todo[mb_strtolower($n)] = $n;
            }
        }
        $found = count(array_unique($names)) - count($todo);
        $used = [];
        // containers searched before (.quellen.json): only new ones are unpacked again — the textures no Archicad
        // has would otherwise cost every start a minute
        $stateFile = "$this->outDir/.quellen.json";
        $searched = json_decode((string) @file_get_contents($stateFile), true);
        $searched = is_array($searched) ? $searched : [];
        $seen = [];
        foreach ($sources ?? self::archicadSources() as $s) {
            if ($todo === []) {
                break;
            }
            // the same container in two installations (AC27 and AC27AUT, the 27 catalogue inside AC28): once
            $key = basename($s['container']) . ':' . (int) @filesize($s['container']);
            $stamp = $key . ':' . (int) @filemtime($s['container']);
            if (isset($seen[$key]) || in_array($stamp, $searched, true)) {
                continue;
            }
            $seen[$key] = true;
            $searched[] = $stamp;
            $tmp = "$this->outDir/.auspacken-" . bin2hex(random_bytes(4));
            try {
                $this->log('Archicad ' . $s['version'] . ': ' . basename($s['container']));
                $cmd = $s['kind'] === 'libpack' ? 'extractpackage' : 'extractcontainer';
                exec(escapeshellarg($s['converter']) . " $cmd " . escapeshellarg($s['container']) . ' ' . escapeshellarg($tmp) . ' 2>&1', $o, $code);
                if ($code !== 0 || !is_dir($tmp)) {
                    $this->log('  nicht auspackbar');
                    continue;
                }
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS));
                $hits = 0;
                foreach ($it as $f) {
                    $key = mb_strtolower(pathinfo($f->getFilename(), PATHINFO_FILENAME));
                    if (isset($todo[$key]) && preg_match('/\.(jpe?g|png)$/i', $f->getFilename()) === 1
                        && self::convert($f->getPathname(), "$this->outDir/" . self::fileName($todo[$key]))) {
                        unset($todo[$key]);
                        $hits++;
                    }
                }
                $found += $hits;
                if ($hits > 0) {
                    $used[] = basename($s['container']) . " (Archicad {$s['version']})";
                }
                $this->log("  $hits Texturen übernommen");
            } finally {
                self::remove($tmp);
            }
        }

        @file_put_contents($stateFile, json_encode(array_values(array_unique($searched)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['found' => $found, 'missing' => array_values($todo), 'sources' => $used];
    }

    /** JPEG with the long side ≤ SIZE px (GD; PNG transparency on white). */
    private static function convert(string $src, string $target): bool
    {
        $img = preg_match('/\.png$/i', $src) === 1 ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src);
        if ($img === false) {
            return false;
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $k = min(1.0, self::SIZE / max($w, $h, 1));
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $ok = imagejpeg($out, "$target.tmp", 82) && rename("$target.tmp", $target);
        imagedestroy($img);
        imagedestroy($out);

        return $ok;
    }

    /** LP_XMLConverter inside an Archicad folder (macOS app bundle or Windows installation). */
    private static function converterIn(string $root): ?string
    {
        // up to Archicad 29 inside LP_XMLConverter.app, from Archicad 30 the bare program next to Archicad itself
        foreach ([...(glob("$root/*.app/Contents/MacOS/LP_XMLConverter.app/Contents/MacOS/LP_XMLConverter") ?: []),
            ...(glob("$root/*.app/Contents/MacOS/LP_XMLConverter") ?: []), "$root/LP_XMLConverter.exe"] as $c) {
            if (is_file($c) && is_executable($c)) {
                return $c;
            }
        }

        return null;
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    private function log(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }
}
