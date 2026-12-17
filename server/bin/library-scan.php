<?php

declare(strict_types=1);

/**
 * Runs every script of every object under <gdl-root>/<project>/02_source/<object>
 * through the interpreter and groups the errors (developer tool for coverage).
 *
 * Usage: php bin/library-scan.php <root> [--detail]   (or GDL_DEVELOP=<root>)
 */

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\MacroLibrary;
use GdlWeb\Gdl\ParameterSet;

require __DIR__ . '/../vendor/autoload.php';

$root = isset($argv[1]) && !str_starts_with($argv[1], '--') ? $argv[1] : (getenv('GDL_DEVELOP') ?: '');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Ordner mit den GDL-Projekten angeben: php bin/library-scan.php <Ordner> (oder GDL_DEVELOP)\n");
    exit(1);
}
$detail = in_array('--detail', $argv, true);
$engine = new Engine();
$files = ['parameter' => '2-Parameter-Script.gdl', '2d' => '3-2D-Script.gdl', '3d' => '4-3D-Script.gdl', 'ui' => '5-Interface-Script.gdl'];

// CALL resolves within the project: GSM name → source folder (duplicates: newest master script)
$libraries = [];
foreach (glob($root . '/*/02_source/{*,*/*}/1-Master-Script.gdl', GLOB_BRACE) ?: [] as $f) {
    $project = dirname($f, 3);
    $project = str_ends_with(dirname($f, 2), '/02_source') ? $project : dirname($f, 4);
    $name = basename(dirname($f));
    $prev = $libraries[$project][$name] ?? null;
    if ($prev === null || filemtime($f) > filemtime("$prev/1-Master-Script.gdl")) {
        $libraries[$project][$name] = dirname($f);
    }
}
$macroLibs = [];

$stats = ['objects' => 0, 'runs' => 0, 'ok' => 0];
$errors = [];
$warnings = [];
foreach (glob($root . '/*/02_source/{*,*/*}/1-Master-Script.gdl', GLOB_BRACE) ?: [] as $masterFile) {
    $dir = dirname($masterFile);
    if (!is_file("$dir/Parameters.xml")) {
        continue;
    }
    $stats['objects']++;
    try {
        $params = ParameterSet::fromXml((string) file_get_contents("$dir/Parameters.xml"));
    } catch (Throwable $e) {
        $errors['Parameters.xml: ' . $e->getMessage()][] = $dir;
        continue;
    }
    $master = (string) file_get_contents($masterFile);
    $project = str_ends_with(dirname($dir), '/02_source') ? dirname($dir, 2) : dirname($dir, 3);
    $engine->useMacros($macroLibs[$project] ??= new MacroLibrary($libraries[$project] ?? []));
    foreach ($files as $type => $file) {
        $src = is_file("$dir/$file") ? (string) file_get_contents("$dir/$file") : '';
        if (trim($src) === '') {
            continue;
        }
        $stats['runs']++;
        $r = $engine->run($master, $src, $type, $params);
        if ($r->ok()) {
            $stats['ok']++;
        } else {
            $msg = preg_replace('/\b[A-Z_][A-Z0-9_]{2,}\b/', 'X', $r->error['message']);
            $errors[$msg][] = sprintf('%s [%s Z.%d] %s', basename(dirname($dir, 2)) . '/' . basename($dir), $r->error['script'], $r->error['line'], $r->error['message']);
        }
        foreach ($r->warnings as $w) {
            $key = preg_replace('/\b[A-Z_][A-Z0-9_]*\b(?= wird| ist| braucht)/', 'X', $w['message']);
            $warnings[$w['message']] = ($warnings[$w['message']] ?? 0) + 1;
        }
    }
}

printf("Objekte: %d, Skriptläufe: %d, fehlerfrei: %d (%.0f %%)\n\n", $stats['objects'], $stats['runs'], $stats['ok'], $stats['runs'] ? 100 * $stats['ok'] / $stats['runs'] : 0);
uasort($errors, fn ($a, $b) => count($b) <=> count($a));
echo "Fehler nach Art:\n";
foreach ($errors as $msg => $where) {
    printf("  %4d × %s\n", count($where), $msg);
    if ($detail) {
        foreach (array_slice($where, 0, (int) (getenv("SCAN_DETAIL") ?: 3)) as $w) {
            echo "         $w\n";
        }
    }
}
if ($detail) {
    arsort($warnings);
    echo "\nHäufigste Warnungen:\n";
    foreach (array_slice($warnings, 0, 25, true) as $msg => $n) {
        printf("  %4d × %s\n", $n, $msg);
    }
}
