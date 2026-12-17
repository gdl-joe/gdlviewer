<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use GdlWeb\Settings;
use RuntimeException;

/**
 * Archicad library packages (.libpack, from Archicad 28): a GLCF container holding one library container (.lcf),
 * localisation (.po, path name tables per country) and package.info — name, packageID, subversion and the packages
 * it depends on:
 *
 *   <Package displayName="Road Signs JPN" packageID="726424BC-…" version="1" subversion="2" requiredACVersion="28" …>
 *     <LCFPath … lcfPath="Road Signs JPN.lcf"/>
 *     <Dependencies><Dependency displayName="Essential Library" packageID="1201605C-…" minSubVersion="3"/></Dependencies>
 *
 * Objects of a package call macros of its dependencies (Road Signs JPN: FM_types from the Essential Library), so a
 * package is read together with them. package.info lies uncompressed somewhere in the container (People: after
 * 3 MB, Surface Catalog: after 16 MB) and is read without unpacking; results are kept in <storage>/cache/libpacks.json.
 */
final class LibPack
{
    private const int CHUNK = 1 << 20;

    /** @var array<string, array{stamp: string, info: ?array}>|null */
    private static ?array $cache = null;

    /** @var list<string>|null tests: these files instead of the installed Archicads */
    private static ?array $installedOverride = null;

    /** Tests: fixed list of "installed" packages (null: the real ones); also forgets what was read. */
    public static function useInstalled(?array $files): void
    {
        self::$installedOverride = $files;
        self::$cache = null;
    }

    /**
     * package.info of a package, null when the file has none.
     *
     * @return array{name: string, id: string, subversion: int, requiredAC: int, lcf: string, dependencies: list<array{name: string, id: string, minSubVersion: int}>}|null
     */
    public static function info(string $file): ?array
    {
        $stamp = (int) @filesize($file) . ':' . (int) @filemtime($file);
        self::$cache ??= self::loadCache();
        if (isset(self::$cache[$file]) && self::$cache[$file]['stamp'] === $stamp) {
            return self::$cache[$file]['info'];
        }
        $info = self::parse(self::readPackageInfo($file));
        self::$cache[$file] = ['stamp' => $stamp, 'info' => $info];
        self::saveCache();

        return $info;
    }

    /**
     * Read the <Package …>…</Package> element from the container, chunk by chunk (with an overlap, so a tag on the
     * border of two chunks is found).
     */
    public static function readPackageInfo(string $file): string
    {
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return '';
        }
        $buffer = '';
        try {
            while (!feof($h)) {
                $buffer .= (string) fread($h, self::CHUNK);
                $start = strpos($buffer, '<Package ');
                if ($start !== false) {
                    $end = strpos($buffer, '</Package>', $start);
                    if ($end !== false) {
                        return substr($buffer, $start, $end - $start + 10);
                    }
                    $buffer = substr($buffer, $start); // keep the beginning, read on to the end tag
                    if (strlen($buffer) > 4 * self::CHUNK) {
                        return '';
                    }
                } else {
                    $buffer = substr($buffer, -64);
                }
            }
        } finally {
            fclose($h);
        }

        return '';
    }

    /** @return array{name: string, id: string, subversion: int, requiredAC: int, lcf: string, dependencies: list<array{name: string, id: string, minSubVersion: int}>}|null */
    public static function parse(string $xml): ?array
    {
        if ($xml === '' || preg_match('/<Package\s([^>]*)>/', $xml, $m) !== 1) {
            return null;
        }
        $attr = self::attributes($m[1]);
        if (($attr['packageID'] ?? '') === '') {
            return null;
        }
        $lcf = preg_match('/<LCFPath\s([^>]*)\/?>/', $xml, $l) === 1 ? (self::attributes($l[1])['lcfPath'] ?? '') : '';
        $deps = [];
        preg_match_all('/<Dependency\s([^>]*)\/?>/', $xml, $d);
        foreach ($d[1] as $a) {
            $a = self::attributes($a);
            if (($a['packageID'] ?? '') !== '') {
                $deps[] = ['name' => (string) ($a['displayName'] ?? $a['packageID']), 'id' => strtoupper($a['packageID']), 'minSubVersion' => (int) ($a['minSubVersion'] ?? 0)];
            }
        }

        return ['name' => (string) ($attr['displayName'] ?? ''), 'id' => strtoupper($attr['packageID']), 'subversion' => (int) ($attr['subversion'] ?? 0),
            'requiredAC' => (int) ($attr['requiredACVersion'] ?? 0), 'lcf' => basename($lcf), 'dependencies' => $deps];
    }

    /**
     * Packages of the installed Archicad versions (macOS /Applications/Graphisoft/*, Windows Program Files\Graphisoft\*),
     * in the program folder and one level below ("Archicad Bibliothekspakete", "Archicad Library Packages" …).
     *
     * @return list<string>
     */
    public static function installed(): array
    {
        if (self::$installedOverride !== null) {
            return self::$installedOverride;
        }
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
            array_push($out, ...(glob("$root/*.libpack") ?: []), ...(glob("$root/*/*.libpack") ?: []));
        }

        return array_values(array_unique($out));
    }

    /**
     * The packages $packages depend on, directly and through each other, as files: each packageID once, at least
     * the subversion asked for. $groups are searched in order — the first group with a fitting package wins (packages
     * next to the collection before those of the installed Archicads), within a group the highest subversion. A
     * candidate whose file name is the display name of the dependency is looked at first, so not every
     * package.info has to be read.
     *
     * @param list<array{name: string, id: string, subversion: int, requiredAC: int, lcf: string, dependencies: list<array{name: string, id: string, minSubVersion: int}>}> $packages
     * @param list<string> ...$groups
     * @return array{found: array<string, array{file: string, info: array}>, missing: list<string>}
     */
    public static function resolve(array $packages, array ...$groups): array
    {
        $found = [];
        $missing = [];
        $have = array_flip(array_column($packages, 'id'));
        $queue = [];
        foreach ($packages as $p) {
            array_push($queue, ...$p['dependencies']);
        }
        $byName = [];
        foreach ($groups as $g => $files) {
            foreach ($files as $f) {
                $byName[$g][mb_strtolower(pathinfo($f, PATHINFO_FILENAME))][] = $f;
            }
        }
        while ($queue !== []) {
            $dep = array_shift($queue);
            if (isset($have[$dep['id']])) {
                continue;
            }
            $have[$dep['id']] = true;
            $best = null;
            foreach ($groups as $g => $files) {
                // not under its display name (renamed file, other language): every file of the group once
                $best = self::best($dep, $byName[$g][mb_strtolower($dep['name'])] ?? []) ?? self::best($dep, $files);
                if ($best !== null) {
                    break;
                }
            }
            if ($best === null) {
                $missing[] = $dep['name'];
                continue;
            }
            $found[$dep['id']] = $best;
            array_push($queue, ...$best['info']['dependencies']);
        }

        return ['found' => $found, 'missing' => array_values(array_unique($missing))];
    }

    /**
     * Unpack a package: the container into a temporary folder ("extractpackage"), its library container into $dir
     * ("extractcontainer"), its dictionaries into $dictionaries (default $dir/.lokalisierung); the temporary folder
     * is removed.
     */
    public static function unpack(string $file, string $dir, ?string $dictionaries = null): void
    {
        $converter = GsmConverter::converter();
        $tmp = $dir . '.paket-' . bin2hex(random_bytes(4));
        try {
            exec(escapeshellarg($converter) . ' extractpackage ' . escapeshellarg($file) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out, $code);
            if ($code !== 0 || !is_dir($tmp)) {
                throw new RuntimeException('Paket lässt sich nicht auspacken: ' . trim(implode(' ', array_slice($out, -2))));
            }
            $lcf = self::info($file)['lcf'] ?? '';
            $lcf = $lcf !== '' && is_file("$tmp/$lcf") ? "$tmp/$lcf" : (glob("$tmp/*.lcf") ?: [''])[0];
            if ($lcf === '') {
                throw new RuntimeException('Im Paket liegt kein Bibliothekscontainer (.lcf)');
            }
            exec(escapeshellarg($converter) . ' extractcontainer ' . escapeshellarg($lcf) . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
            if ($code !== 0) {
                throw new RuntimeException('Container im Paket lässt sich nicht auspacken: ' . trim(implode(' ', array_slice($out, -2))));
            }
            // the dictionaries (ObjectTexts): hidden next to the objects, so the importer leaves them alone
            $loc = $dictionaries ?? "$dir/" . ObjectTexts::FOLDER;
            @mkdir($loc, 0750, true);
            foreach ([...(glob("$tmp/Localization/Dictionaries/*.po") ?: []), ...(glob("$tmp/Localization/*.json") ?: [])] as $f) {
                copy($f, "$loc/" . basename($f));
            }
        } finally {
            self::remove($tmp);
        }
    }

    /**
     * @param array{name: string, id: string, minSubVersion: int} $dep
     * @param list<string> $files
     * @return array{file: string, info: array}|null
     */
    private static function best(array $dep, array $files): ?array
    {
        $best = null;
        foreach ($files as $f) {
            $info = self::info($f);
            if ($info !== null && $info['id'] === $dep['id'] && $info['subversion'] >= $dep['minSubVersion']
                && ($best === null || $info['subversion'] > $best['info']['subversion'])) {
                $best = ['file' => $f, 'info' => $info];
            }
        }

        return $best;
    }

    /** @return array<string, string> */
    private static function attributes(string $s): array
    {
        preg_match_all('/([A-Za-z_][\w.-]*)="([^"]*)"/', $s, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $a) {
            $out[$a[1]] = html_entity_decode($a[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $out;
    }

    private static function cacheFile(): string
    {
        return Settings::storage() . '/cache/libpacks.json';
    }

    /** @return array<string, array{stamp: string, info: ?array}> */
    private static function loadCache(): array
    {
        $c = json_decode((string) @file_get_contents(self::cacheFile()), true);

        return is_array($c) ? $c : [];
    }

    private static function saveCache(): void
    {
        $f = self::cacheFile();
        @mkdir(dirname($f), 0750, true);
        if (@file_put_contents("$f.tmp", json_encode(self::$cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @rename("$f.tmp", $f);
        }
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
}
