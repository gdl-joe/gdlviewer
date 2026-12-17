<?php

declare(strict_types=1);

namespace GdlWeb\Storage;

use GdlWeb\Settings;
use Throwable;

/**
 * Keeps the libraries entered in config.json ("sources") up to date in the store. Each entry is
 *
 *   a project folder (01_gsms + 02_source)   → one library, imported like bin/import-library.php (ProjectImporter)
 *   a folder holding such project folders    → one library per project
 *   any other folder                         → one library of whatever it holds (FolderImporter: source folders,
 *                                              HSF, library-part XML, GSM)
 *
 * plus every collection folder with sources in the main folder (Settings::library(), LibraryFolders): one library
 * per subfolder, id = folder name, title and openSource from its ordner.json. Library containers (.lcf) and
 * packages (.libpack) are unpacked with the converter first; a package brings the packages it depends on along
 * (LibPack: from its package.info, found next to it or in the installed Archicad) as libraries of their own that
 * are no collections ("dependency") — their macros are what CALL finds after the package's own ones ("dependsOn").
 *
 * A library is imported again only when a file of its sources changed (stamp of path, time and size in
 * libraries/<id>/sync.json); libraries that are not in config.json stay as they are (imported by hand).
 */
final class LibrarySync
{
    /** Raise when the importers change in a way that needs every library imported again. */
    private const int VERSION = 2; // 2: drawn 2D symbols (FRAGMENT2)

    /** @param \Closure(string, bool): void|null $log line, is error */
    public function __construct(private readonly ObjectStore $store, private readonly ?\Closure $log = null)
    {
    }

    /**
     * The libraries the config entries stand for.
     *
     * @return list<array{id: string, title: string, path: string, kind: string, openSource: bool, pictures: ?string, exclude: list<string>, dependency?: bool, dependsOn?: list<string>, missing?: list<string>}>
     */
    public static function libraries(bool $foldersOnly = false): array
    {
        $out = $foldersOnly ? [] : self::configLibraries();
        // collections of the main folder (LibraryFolders::collections): a project is read as a project
        $root = Settings::library();
        foreach (LibraryFolders::collections($root) as $id => $dir) {
            $s = LibraryFolders::readSettings(LibraryFolders::settingsFile($root, $id, Settings::librarySettings(), $dir));
            $name = (string) preg_replace('/\.(project|lcf|libpack)$/i', '', basename($dir));
            if (is_file($dir)) {
                $out[] = ['id' => $id, 'title' => is_string($s['title'] ?? null) && trim($s['title']) !== '' ? trim($s['title']) : $name,
                    'path' => $dir, 'kind' => strtolower(pathinfo($dir, PATHINFO_EXTENSION)) === 'libpack' ? 'libpack' : 'lcf',
                    'openSource' => ($s['openSource'] ?? false) === true, 'pictures' => null, 'exclude' => []];
                continue;
            }
            // a project without exactly one library folder in 01_gsms (new or several): its sources as a plain folder
            $project = ProjectImporter::isProject($dir) && ProjectImporter::libraryFolder($dir) !== null;
            if (!$project && ProjectImporter::isProject($dir)) {
                $dir = is_dir("$dir/02_source") ? "$dir/02_source" : "$dir/source";
            }
            $out[] = ['id' => $id,
                'title' => is_string($s['title'] ?? null) && trim($s['title']) !== '' ? trim($s['title']) : $name,
                'path' => $dir, 'kind' => $project ? 'project' : 'folder', 'openSource' => ($s['openSource'] ?? false) === true, 'pictures' => null, 'exclude' => []];
        }

        return self::withDependencies($out, $root);
    }

    /**
     * Add the packages the .libpack collections depend on: as the collection itself when it is one, else as a
     * library "paket-<name>" of its own. Each collection learns the ids of all its packages (dependsOn), in the
     * order they were found (direct dependencies first), and the names of those not found anywhere (missing).
     *
     * @param list<array<string, mixed>> $libs
     * @return list<array<string, mixed>>
     */
    private static function withDependencies(array $libs, string $root): array
    {
        $packs = array_filter($libs, fn ($l) => $l['kind'] === 'libpack');
        if ($packs === []) {
            return $libs;
        }
        $byFile = [];
        foreach ($libs as $l) {
            $byFile[realpath($l['path']) ?: $l['path']] = $l['id'];
        }
        // packages next to the collections first (the user's choice), then those of the installed Archicads
        $groups = [glob(rtrim($root, '/\\') . '/*.libpack') ?: [], LibPack::installed()];
        $extra = [];
        foreach ($libs as $i => $l) {
            if ($l['kind'] !== 'libpack') {
                continue;
            }
            $info = LibPack::info($l['path']);
            if ($info === null) {
                continue;
            }
            $r = LibPack::resolve([$info], ...$groups);
            $ids = [];
            foreach ($r['found'] as $dep) {
                $file = realpath($dep['file']) ?: $dep['file'];
                $id = $byFile[$file] ?? null;
                if ($id === null) {
                    $id = substr('paket-' . ObjectStore::slug($dep['info']['name'] !== '' ? $dep['info']['name'] : pathinfo($file, PATHINFO_FILENAME)), 0, 64);
                    $byFile[$file] = $id;
                    $extra[$id] = ['id' => $id, 'title' => $dep['info']['name'], 'path' => $dep['file'], 'kind' => 'libpack', 'openSource' => false,
                        'pictures' => null, 'exclude' => [], 'dependency' => true];
                }
                $ids[] = $id;
            }
            $libs[$i]['dependsOn'] = $ids;
            $libs[$i]['missing'] = $r['missing'];
        }
        // a package needed only as a dependency also knows its own dependencies (macros of macros)
        foreach ($extra as $id => $e) {
            $info = LibPack::info($e['path']);
            $r = $info === null ? ['found' => []] : LibPack::resolve([$info], ...$groups);
            $extra[$id]['dependsOn'] = array_values(array_filter(array_map(fn ($d) => $byFile[realpath($d['file']) ?: $d['file']] ?? null, $r['found'])));
        }

        return [...$libs, ...array_values($extra)];
    }

    /** @return list<array{id: string, title: string, path: string, kind: string, openSource: bool, pictures: ?string, exclude: list<string>}> */
    private static function configLibraries(): array
    {
        $out = [];
        foreach (Settings::sources() as $s) {
            $path = $s['path'];
            $lib = fn (string $dir, string $kind, ?string $id, ?string $title) => [
                'id' => $id ?? ObjectStore::slug((string) preg_replace('/\.project$/', '', basename($dir))),
                'title' => $title ?? (string) preg_replace('/\.project$/', '', basename($dir)),
                'path' => $dir, 'kind' => $kind, 'openSource' => $s['openSource'], 'pictures' => $s['pictures'], 'exclude' => $s['exclude'],
            ];
            if (ProjectImporter::isProject($path)) {
                $out[] = $lib($path, 'project', $s['id'], $s['title']);
                continue;
            }
            $projects = array_values(array_filter(glob("$path/*", GLOB_ONLYDIR) ?: [], [ProjectImporter::class, 'isProject']));
            if ($projects !== []) {
                foreach ($projects as $p) {
                    $out[] = $lib($p, 'project', null, null);
                }
                continue;
            }
            $out[] = $lib($path, 'folder', $s['id'], $s['title']);
        }

        return $out;
    }

    /**
     * Check every library and import what changed.
     *
     * @param bool $force import even without changes
     * @param string|null $only library id
     * @return list<array{id: string, title: string, kind: string, status: string, message: string}>
     */
    public function run(bool $force = false, ?string $only = null, bool $foldersOnly = false): array
    {
        $results = [];
        $seen = [];
        foreach (self::libraries($foldersOnly) as $lib) {
            if ($only !== null && $lib['id'] !== $only) {
                continue;
            }
            $r = ['id' => $lib['id'], 'title' => $lib['title'], 'kind' => $lib['kind'], 'status' => '', 'message' => ''];
            if (isset($seen[$lib['id']]) || preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/', $lib['id']) !== 1) {
                $results[] = ['status' => 'fehler', 'message' => isset($seen[$lib['id']]) ? 'Kennung doppelt – Eintrag übersprungen' : 'Ungültige Kennung'] + $r;
                continue;
            }
            $seen[$lib['id']] = true;
            if (!is_dir($lib['path']) && !(in_array($lib['kind'], ['lcf', 'libpack'], true) && is_file($lib['path']))) {
                $results[] = ['status' => 'fehlt', 'message' => 'Pfad nicht gefunden: ' . $lib['path']] + $r;
                continue;
            }
            try {
                $stamp = $this->stamp($lib);
                $state = $this->store->libraryState($lib['id']);
                if (!$force && ($state['stamp'] ?? null) === $stamp) {
                    $results[] = ['status' => 'unverändert'] + $r;
                    continue;
                }
                $this->log("Bibliothek {$lib['id']} ({$lib['title']}): " . ($lib['kind'] === 'project' ? 'Projekt' : 'Ordner') . " {$lib['path']}", false);
                $report = match ($lib['kind']) {
                    'project' => (new ProjectImporter($this->store, $this->log))->import($lib['path'], $lib['id'], $lib['title'], $lib['pictures'], $lib['openSource']),
                    // library container: unpacked with the converter into the store, then read like a folder
                    'lcf', 'libpack' => (new FolderImporter($this->store, $this->log))->import($this->unpack($lib), $lib['id'], $lib['title'], $lib['openSource']),
                    default => (new FolderImporter($this->store, $this->log))->import($lib['path'], $lib['id'], $lib['title'], $lib['openSource'], $lib['exclude']),
                };
                $this->store->saveLibraryState($lib['id'], ['stamp' => $stamp, 'synced' => date('c'), 'report' => $report]
                    + ['dependency' => ($lib['dependency'] ?? false) === true, 'dependsOn' => $lib['dependsOn'] ?? [], 'missing' => $lib['missing'] ?? []]);
                $missing = $lib['missing'] ?? [];
                $results[] = ['status' => 'aktualisiert', 'message' => self::describe($report)
                    . ($missing !== [] ? ' · Pakete fehlen: ' . implode(', ', $missing) : '')] + $r;
            } catch (Throwable $e) {
                $results[] = ['status' => 'fehler', 'message' => $e->getMessage()] + $r;
            }
        }

        return $results;
    }

    /**
     * Automatic update on requests of the local viewer: at most every $interval seconds, never two at once
     * (a request finding another one busy goes on with what is in the store). Errors only go to the log.
     */
    public function maybeRun(int $interval, string $stateDir, bool $foldersOnly = false): void
    {
        if ($interval <= 0 || (($foldersOnly || Settings::sources() === []) && !is_dir(Settings::library()))) {
            return;
        }
        $check = "$stateDir/sync-check" . ($foldersOnly ? '-folders' : '');
        if (is_file($check) && time() - (int) filemtime($check) < $interval) {
            return;
        }
        if (!is_dir($stateDir) && !@mkdir($stateDir, 0750, true) && !is_dir($stateDir)) {
            return;
        }
        $fh = @fopen("$stateDir/sync.lock", 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            touch($check);
            @set_time_limit(600);
            $problems = [];
            foreach ($this->run(foldersOnly: $foldersOnly) as $r) {
                if ($r['status'] === 'fehler' || $r['status'] === 'fehlt') {
                    error_log("GDL Web Viewer, Bibliothek {$r['id']}: {$r['message']}");
                    $problems[] = "{$r['title']}: {$r['message']}";
                }
            }
            file_put_contents("$stateDir/sync-problems.json", json_encode($problems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            error_log('GDL Web Viewer, Abgleich: ' . $e->getMessage());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * What keeps sources from being read, for the status bar of the local viewer: a broken config.json, missing
     * paths and failed libraries of the last automatic check (stateDir/sync-problems.json). Contains paths —
     * only for requests from this computer.
     *
     * @return list<string>
     */
    public static function problems(string $stateDir): array
    {
        $error = Settings::error();
        if ($error !== null) {
            return [$error];
        }
        if (Settings::sources() === []) {
            return [];
        }
        $last = json_decode((string) @file_get_contents("$stateDir/sync-problems.json"), true);

        return is_array($last) ? array_values(array_filter($last, 'is_string')) : [];
    }

    /**
     * Unpack a library container (.lcf, "extractcontainer") or package (.libpack, LibPack::unpack) with the
     * LP_XMLConverter into the store: <storage>/lcf/<id> — a fresh folder each time, as the container changed.
     *
     * @param array{path: string, id: string} $lib
     */
    private function unpack(array $lib): string
    {
        $dir = Settings::storage() . '/lcf/' . $lib['id'];
        if (is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
        }
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Ordner zum Auspacken kann nicht angelegt werden');
        }
        // the GSM of the container into a hidden folder (the importer skips it), the dictionaries of a package
        // next to it (ObjectTexts)
        $raw = "$dir/.container";
        if ($lib['kind'] === 'libpack') {
            LibPack::unpack($lib['path'], $raw, "$dir/" . ObjectTexts::FOLDER);
        } else {
            exec(escapeshellarg(GsmConverter::converter()) . ' extractcontainer ' . escapeshellarg($lib['path']) . ' ' . escapeshellarg($raw) . ' 2>&1', $out, $code);
            if ($code !== 0) {
                throw new \RuntimeException('Container lässt sich nicht auspacken: ' . trim(implode(' ', array_slice($out, -2))));
            }
        }
        // all GSM to HSF in one run of the converter ("l2hsf": Chairs, 93 parts, 1.5 s — one call per GSM took
        // 1.2 s each); HSF is read directly. Should it fail, the GSM themselves are read (one call each).
        $hsf = "$dir/.hsf";
        exec(escapeshellarg(GsmConverter::converter()) . ' l2hsf ' . escapeshellarg($raw) . ' ' . escapeshellarg($hsf) . ' 2>&1', $out, $code);
        if ($code !== 0 || glob("$hsf/*") === []) {
            $this->log('l2hsf nicht möglich, die GSM werden einzeln umgewandelt', false);

            return $raw;
        }
        foreach (scandir($hsf) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                rename("$hsf/$f", "$dir/$f");
            }
        }
        @rmdir($hsf);
        self::removeTree($raw);

        return $dir;
    }

    private static function removeTree(string $dir): void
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

    /** @param array{path: string, kind: string, id: string, title: string, openSource: bool, pictures: ?string, exclude: list<string>} $lib */
    private function stamp(array $lib): string
    {
        $parts = [self::VERSION, json_encode([$lib['id'], $lib['title'], $lib['openSource'], $lib['pictures'], $lib['exclude'],
            $lib['dependsOn'] ?? [], $lib['missing'] ?? [], $lib['dependency'] ?? false])];
        if (in_array($lib['kind'], ['lcf', 'libpack'], true)) {
            $parts[] = filesize($lib['path']) . ':' . filemtime($lib['path']);
        } elseif ($lib['kind'] === 'project') {
            // only what the project import reads (backups and documents next to it do not count)
            foreach (['01_gsms', '02_source', 'source', '05_library_xml', 'library_xml', '03_bitmaps'] as $sub) {
                $parts[] = $sub . ':' . FolderImporter::stamp($lib['path'] . "/$sub");
            }
        } else {
            $parts[] = FolderImporter::stamp($lib['path'], $lib['exclude']);
        }

        return md5(implode("\n", $parts));
    }

    /** @param array<string, int> $report */
    private static function describe(array $report): string
    {
        $out = ["{$report['objects']} Objekte"];
        if (isset($report['updated'])) {
            $out[] = "{$report['updated']} neu eingelesen";
        }
        if (!empty($report['removed'])) {
            $out[] = "{$report['removed']} entfernt";
        }
        $out[] = "{$report['images']} Bilder";
        if (!empty($report['texts'])) {
            $out[] = "{$report['texts']} Textdateien";
        }
        if (!empty($report['problems'])) {
            $out[] = "{$report['problems']} Probleme";
        }

        return implode(', ', $out);
    }

    private function log(string $line, bool $error): void
    {
        if ($this->log !== null) {
            ($this->log)($line, $error);
        }
    }
}
