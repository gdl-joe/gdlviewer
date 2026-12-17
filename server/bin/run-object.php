<?php

declare(strict_types=1);

/**
 * Run one script of an imported object and print a summary (developer tool, never exposed via web).
 *
 * Usage: php bin/run-object.php <id> <master|2d|3d|ui|parameter> [--elements] [--json]
 */

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

if ($argc < 3) {
    fwrite(STDERR, "Aufruf: php bin/run-object.php <id> <master|2d|3d|ui|parameter> [--elements] [--json]\n");
    exit(1);
}
[$id, $type] = [$argv[1], $argv[2]];
$store = new ObjectStore(dirname(__DIR__) . '/storage/objects');
if (!$store->has($id)) {
    fwrite(STDERR, "Objekt $id nicht gefunden\n");
    exit(1);
}

$params = ParameterSet::fromXml($store->parametersXml($id));
$master = $store->script($id, 'master');
// "master" alone: run the master script as if for the 2D script, with an empty 2D script
$script = $type === 'master' ? '' : $store->script($id, $type);
$result = (new Engine())->run($master, $script, $type === 'master' ? '2d' : $type, $params);

if (in_array('--json', $argv, true)) {
    echo json_encode([
        'error' => $result->error, 'warnings' => $result->warnings, 'prints' => $result->prints,
        'paramChanges' => $result->paramChanges, 'elements' => count($result->elements),
        'ops' => $result->ops, 'ms' => $result->ms,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($result->ok() ? 0 : 2);
}

printf("%s / %s: %s — %d Operationen, %.1f ms, %d Elemente\n", $id, $type, $result->ok() ? 'OK' : 'FEHLER', $result->ops, $result->ms, count($result->elements));
if ($result->error !== null) {
    printf("  Fehler: [%s Z.%d] %s\n", $result->error['script'], $result->error['line'], $result->error['message']);
}
foreach ($result->warnings as $w) {
    printf("  Warnung: [%s Z.%d] %s\n", $w['script'], $w['line'], $w['message']);
}
foreach ($result->paramChanges as $name => $value) {
    printf("  PARAMETERS %s = %s\n", $name, is_array($value) ? json_encode($value) : var_export($value, true));
}
if (in_array('--elements', $argv, true)) {
    $counts = array_count_values(array_map(fn ($e) => $e['cmd'], $result->elements));
    arsort($counts);
    foreach ($counts as $cmd => $n) {
        printf("  %-14s %d\n", $cmd, $n);
    }
}
exit($result->ok() ? 0 : 2);
