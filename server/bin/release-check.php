<?php

declare(strict_types=1);

/**
 * Release check of a GDL object (Dev\ReleaseCheck): every visible, unlocked parameter through its values and edge cases,
 * then random combinations; reports errors with the values that cause them, new warnings and slow calculations.
 *
 * Usage: php bin/release-check.php <object folder in <project>/02_source> [--kombinationen N] [--alle] [--seed N] [--json]
 *        php bin/release-check.php --id <id in storage/objects> …
 *
 * The folder is read where it lies, with the macros of its project (like the live preview). Exit code 2 when a problem
 * was found. Each problem names a gdl-probe.mjs call that shows it (picture, script line).
 */

use GdlWeb\Dev\DevStore;
use GdlWeb\Dev\ReleaseCheck;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';
ini_set('memory_limit', '2G');

$args = array_slice($argv, 1);
$opt = function (string $name, ?string $default = null) use (&$args): ?string {
    $i = array_search($name, $args, true);
    if ($i === false) {
        return $default;
    }
    $v = $args[$i + 1] ?? null;
    array_splice($args, $i, 2);

    return $v;
};
$flag = function (string $name) use (&$args): bool {
    $i = array_search($name, $args, true);
    if ($i === false) {
        return false;
    }
    array_splice($args, $i, 1);

    return true;
};
$id = $opt('--id');
$combinations = (int) $opt('--kombinationen', '50');
$seed = (int) $opt('--seed', '1');
$all = $flag('--alle');
$json = $flag('--json');
$folder = $args[0] ?? null;

if ($id !== null) {
    $store = new ObjectStore(dirname(__DIR__) . '/storage/objects');
    if (!$store->has($id)) {
        fwrite(STDERR, "Objekt $id nicht im Speicher\n");
        exit(1);
    }
    $probe = null;
} else {
    $dir = $folder !== null ? realpath($folder) : false;
    $at = $dir === false ? false : strrpos($dir, '/02_source/');
    if ($dir === false || $at === false || !is_file("$dir/" . ObjectStore::PARAMETERS_FILE)) {
        fwrite(STDERR, "Aufruf: php bin/release-check.php <Projekt>/02_source/<Objekt> [--kombinationen N] [--alle] [--seed N] [--json]\n"
            . "        php bin/release-check.php --id <id> …\n");
        exit(1);
    }
    $project = substr($dir, 0, $at);
    $store = new DevStore($project, sys_get_temp_dir() . '/gdlweb-release/' . substr(md5($project), 0, 12));
    $id = $store->idOf($dir) ?? '';
    if ($id === '') {
        fwrite(STDERR, "Kein Objekt in $dir\n");
        exit(1);
    }
    $probe = $dir;
}

$progress = $json ? null : function (int $done, int $total): void {
    if ($done === $total || $done % 10 === 0) {
        fwrite(STDERR, sprintf("\r  %d / %d Fälle", $done, $total));
    }
};
$r = (new ReleaseCheck($store, $id, $progress))->run($combinations, $all, $seed);
if (!$json) {
    fwrite(STDERR, "\n");
}

if ($json) {
    echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($r['problems'] || $r['defaultErrors'] ? 2 : 0);
}

$values = fn (array $v): string => implode(', ', array_map(fn ($k, $x) => $k . '=' . (is_string($x) ? '"' . $x . '"' : (string) $x), array_keys($v), $v));
$probeCall = fn (array $v): string => $probe === null ? '' : '     Ansehen: node "' . dirname(__DIR__, 2) . '/client/scripts/gdl-probe.mjs" "' . $probe . '" '
    . implode(' ', array_map(fn ($k, $x) => '--set ' . escapeshellarg($k . '=' . $x), array_keys($v), $v));
printf("Release-Prüfung: %s — %d Parameter, %d Fälle, %.0f s\n", $id, $r['parameters'], $r['cases'], $r['seconds']);
if ($r['defaultErrors']) {
    echo "FEHLER SCHON MIT VORGABEWERTEN:\n";
    foreach ($r['defaultErrors'] as $e) {
        printf("  %s [%s Z. %d] %s\n", $e['where'], $e['script'], $e['line'], $e['message']);
    }
}
if ($r['problems']) {
    printf("PROBLEME (%d):\n", count($r['problems']));
    foreach ($r['problems'] as $i => $p) {
        printf("  %d. [%s Z. %d] %s (%s) — %d %s, z. B. %s\n", $i + 1, $p['script'], $p['line'], $p['message'], implode(', ', $p['where']),
            $p['count'], $p['count'] === 1 ? 'Fall' : 'Fälle', $values($p['example']));
        if ($probeCall($p['example']) !== '') {
            echo $probeCall($p['example']), "\n";
        }
    }
} elseif (!$r['defaultErrors']) {
    echo "Keine Fehler.\n";
}
if ($r['newWarnings']) {
    printf("Neue Warnungen (%d, mit Vorgabewerten nicht vorhanden):\n", count($r['newWarnings']));
    foreach (array_slice($r['newWarnings'], 0, 20) as $w) {
        printf("  [%s Z. %d] %s — %d×, z. B. %s\n", $w['script'], $w['line'], $w['message'], $w['count'], $values($w['example']));
    }
}
foreach ($r['slow'] as $s) {
    printf("Langsam: %.1f s mit %s\n", $s['ms'] / 1000, $values($s['values']));
}
exit($r['problems'] || $r['defaultErrors'] ? 2 : 0);
