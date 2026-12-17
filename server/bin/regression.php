<?php

declare(strict_types=1);

/**
 * Regression test: computes every placeable object of the storage with its default values
 * (3D, floor plan, settings dialog — exactly what the viewer delivers) and compares a fingerprint
 * per object with the last accepted state in analyse/regression-baseline.json.
 *
 * Fingerprint per view: error, number of elements, commands not drawn, checksum of the output.
 * Checksums react to every change of the geometry — the counts show how big a change is.
 *
 * Usage:
 *   php bin/regression.php                compare with the baseline (exit 1 on new errors)
 *   php bin/regression.php --update       accept the current state as the new baseline
 *   php bin/regression.php --only <text>  only objects whose id contains <text>
 */

use GdlWeb\Service\ModelService;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

$server = dirname(__DIR__);
$baselineFile = dirname($server) . '/analyse/regression-baseline.json';
$update = in_array('--update', $argv, true);
$only = ($i = array_search('--only', $argv, true)) !== false ? (string) ($argv[$i + 1] ?? '') : '';

$store = new ObjectStore("$server/storage/objects");
$objects = array_filter($store->list(), fn (array $o) => $o['placeable'] && ($only === '' || str_contains($o['id'], $only)));

/** checksum of a view's output (geometry, drawing, dialog) — ms timings are left out */
$hash = function (?array $view): string {
    if ($view === null) {
        return '';
    }
    unset($view['ms']);

    return substr(md5(json_encode($view)), 0, 12);
};

$t0 = microtime(true);
$current = [];
foreach ($objects as $o) {
    $id = $o['id'];
    mt_srand(1); // RND reproducible between runs
    try {
        $r = (new ModelService($store, detailedErrors: true))->build($id, [], '', 0.0, null, ['3d', '2d', 'ui']);
        $err = fn (?array $e) => $e === null ? null : trim(($e['script'] ?? '') . (isset($e['line']) ? ' Z.' . $e['line'] : '') . ': ' . ($e['message'] ?? ''));
        $current[$id] = [
            'error' => $err($r['error'] ?? null),
            '3d' => ['error' => $err($r['scene']['error'] ?? null), 'n' => count($r['scene']['bodies'] ?? []), 'cuts' => count($r['scene']['cuts'] ?? []),
                'missing' => $r['scene']['unsupported'] ?? [], 'hash' => $hash($r['scene'] ?? null)],
            '2d' => ['error' => $err($r['plan']['error'] ?? null), 'n' => count($r['plan']['items'] ?? []),
                'missing' => $r['plan']['unsupported'] ?? [], 'hash' => $hash($r['plan'] ?? null)],
            'ui' => ['error' => $err($r['ui']['error'] ?? null), 'n' => count($r['ui']['elements'] ?? []), 'hash' => $hash($r['ui'] ?? null)],
            'warnings' => count($r['messages']['warnings'] ?? []),
        ];
    } catch (Throwable $e) {
        $current[$id] = ['error' => 'Absturz: ' . $e->getMessage()];
    }
}
$seconds = round(microtime(true) - $t0, 1);

/** all error texts of one object */
$errors = fn (array $s): array => array_values(array_filter([$s['error'] ?? null, $s['3d']['error'] ?? null, $s['2d']['error'] ?? null, $s['ui']['error'] ?? null]));

if ($update || !is_file($baselineFile)) {
    $old = is_file($baselineFile) ? (json_decode((string) file_get_contents($baselineFile), true)['objects'] ?? []) : [];
    $objectsOut = $only === '' ? $current : array_replace($old, $current);
    ksort($objectsOut);
    file_put_contents($baselineFile, json_encode(['created' => date('c'), 'objects' => $objectsOut], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    $withErrors = count(array_filter($current, fn ($s) => $errors($s) !== []));
    printf("Basis gespeichert: %d Objekte (%d mit Fehlern) in %s s → %s\n", count($current), $withErrors, $seconds, $baselineFile);
    exit(0);
}

$baseline = json_decode((string) file_get_contents($baselineFile), true)['objects'] ?? [];
$newErrors = $fixed = $changed = $added = [];
foreach ($current as $id => $now) {
    $was = $baseline[$id] ?? null;
    if ($was === null) {
        $added[] = $id . ($errors($now) ? '  ⚠ ' . implode(' | ', $errors($now)) : '');
        continue;
    }
    $e0 = $errors($was);
    $e1 = $errors($now);
    foreach (array_diff($e1, $e0) as $e) {
        $newErrors[] = "$id: $e";
    }
    foreach (array_diff($e0, $e1) as $e) {
        $fixed[] = "$id: $e";
    }
    $diff = [];
    foreach (['3d' => '3D', '2d' => 'Grundriss', 'ui' => 'Dialog'] as $k => $label) {
        if (($was[$k]['hash'] ?? '') === ($now[$k]['hash'] ?? '')) {
            continue;
        }
        $part = "$label " . ($was[$k]['n'] ?? 0) . '→' . ($now[$k]['n'] ?? 0);
        $m0 = array_keys($was[$k]['missing'] ?? []);
        $m1 = array_keys($now[$k]['missing'] ?? []);
        if ($m0 !== $m1) {
            $part .= ' (nicht dargestellt: ' . (implode(',', $m1) ?: '–') . ')';
        }
        $diff[] = $part;
    }
    if ($diff !== []) {
        $changed[] = "$id: " . implode(' · ', $diff);
    }
}
$removed = array_diff(array_keys($only === '' ? $baseline : array_intersect_key($baseline, $current)), array_keys($current));

$section = function (string $title, array $lines): void {
    if ($lines === []) {
        return;
    }
    echo "\n$title (" . count($lines) . "):\n";
    foreach ($lines as $l) {
        echo "  $l\n";
    }
};
printf("%d Objekte in %s s gegen die Basis vom %s\n", count($current), $seconds, substr((string) (json_decode((string) file_get_contents($baselineFile), true)['created'] ?? ''), 0, 16));
$section('NEUE FEHLER', $newErrors);
$section('Behobene Fehler', $fixed);
$section('Geänderte Ausgabe', $changed);
$section('Neue Objekte', $added);
$section('Nicht mehr vorhanden', array_values($removed));
if (!$newErrors && !$fixed && !$changed && !$added && !$removed) {
    echo "Keine Änderungen.\n";
}
echo $changed ? "\nÄnderungen ansehen, dann mit --update als neue Basis übernehmen.\n" : '';
exit($newErrors ? 1 : 0);
