<?php

declare(strict_types=1);

/**
 * Bring the libraries entered in config.json ("sources") up to date: what changed is imported again,
 * the rest stays. The local viewer does the same on its own every "autoSync" seconds.
 *
 * Usage: php bin/sync-sources.php [--alle] [--lib <id>] [--liste] [--ordner [--fortschritt] [--aufraeumen]]
 *   --alle         import every library again, changed or not
 *   --lib          only this library
 *   --liste        only show which libraries the entries stand for
 *   --ordner       only the collections of the main folder ("library", LibraryFolders) — desktop app
 *   --fortschritt  one line per collection when it begins ("<n>/<count> beginnt <id> <title> | ") and as soon as it
 *                  is done: "<n>/<count> <status> <id> <title> | <message>"
 *   --aufraeumen   remove libraries of the store that are no longer collections (folder deleted or renamed)
 * Storage: GDLWEB_STORAGE, else server/storage.
 */

use GdlWeb\Settings;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

$args = array_slice($argv, 1);
$force = in_array('--alle', $args, true);
$i = array_search('--lib', $args, true);
$only = $i === false ? null : ($args[$i + 1] ?? null);

if (Settings::error() !== null) {
    exit(1); // Settings wrote where config.json breaks
}
$folders = in_array('--ordner', $args, true);
if ($folders) {
    $store = new ObjectStore(Settings::storage() . '/objects');
    $sync = new LibrarySync($store);
    $libs = LibrarySync::libraries(foldersOnly: true);
    if (in_array('--aufraeumen', $args, true)) {
        $keep = array_column($libs, 'id');
        foreach ($store->libraryIds() as $id) {
            if (!in_array($id, $keep, true)) {
                $store->removeLibrary($id);
                echo "entfernt $id\n";
            }
        }
    }
    // progress for the viewer (action sync-status): which collection is being read
    $progressFile = Settings::storage() . '/cache/sync-progress.json';
    @mkdir(dirname($progressFile), 0750, true);
    $progress = function (array $state) use ($progressFile): void {
        @file_put_contents("$progressFile.tmp", json_encode($state + ['at' => time()], JSON_UNESCAPED_UNICODE));
        @rename("$progressFile.tmp", $progressFile);
    };
    $changed = 0;
    register_shutdown_function(function () use ($progress, &$changed): void {
        $progress(['running' => false, 'changed' => $changed]);
    });
    $bad = 0;
    foreach ($libs as $n => $lib) {
        if ($only !== null && $lib['id'] !== $only) {
            continue;
        }
        $progress(['running' => true, 'n' => $n + 1, 'total' => count($libs), 'title' => $lib['title'], 'changed' => $changed]);
        if (in_array('--fortschritt', $args, true)) {
            printf("%d/%d beginnt %s %s | \n", $n + 1, count($libs), $lib['id'], $lib['title']);
            flush();
        }
        foreach ($sync->run($force, $lib['id'], foldersOnly: true) as $r) {
            $changed += $r['status'] === 'aktualisiert' ? 1 : 0;
            printf("%d/%d %s %s %s | %s\n", $n + 1, count($libs), $r['status'], $r['id'], $r['title'], $r['message']);
            $bad += in_array($r['status'], ['fehler', 'fehlt'], true) ? 1 : 0;
        }
        flush();
    }
    exit($bad ? 2 : 0);
}
if (Settings::sources() === []) {
    fwrite(STDERR, 'Keine Quellen eingetragen (' . Settings::file() . ', "sources") – Vorlage: config.example.json' . "\n");
    exit(1);
}
if (in_array('--liste', $args, true)) {
    foreach (LibrarySync::libraries() as $l) {
        printf("  %-28s %-8s %s%s\n", $l['id'], $l['kind'] === 'project' ? 'Projekt' : 'Ordner', $l['path'], is_dir($l['path']) ? '' : '  (fehlt)');
    }
    exit(0);
}

$sync = new LibrarySync(new ObjectStore(Settings::storage() . '/objects'), function (string $line, bool $error): void {
    $error ? fwrite(STDERR, "$line\n") : print("$line\n");
});
$bad = 0;
foreach ($sync->run($force, $only) as $r) {
    printf("%-14s %-28s %s\n", $r['status'], $r['id'], $r['message']);
    $bad += in_array($r['status'], ['fehler', 'fehlt'], true) ? 1 : 0;
}
exit($bad ? 2 : 0);
