<?php

declare(strict_types=1);

/**
 * Import a GDL object source folder into the server storage.
 *
 * Usage: php bin/import-object.php <path/to/02_source/ObjectName> [id] [--images <library dir>]
 * The UI pictures come from the project library, e.g. <project>/01_gsms.
 */

use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

if ($argc < 2) {
    fwrite(STDERR, "Aufruf: php bin/import-object.php <02_source/Objektordner> [id]\n");
    exit(1);
}

$store = new ObjectStore(dirname(__DIR__) . '/storage/objects');

$args = $argv;
$imagesDir = null;
if (($i = array_search('--images', $args, true)) !== false) {
    $imagesDir = $args[$i + 1] ?? null;
    array_splice($args, $i, 2);
}

try {
    $meta = $store->import($args[1], $args[2] ?? null);
    printf("Importiert: %s (%d Dateien)\n", $meta['id'], count($meta['files']));
    if ($imagesDir !== null) {
        printf("Bilder: %d\n", $store->importImages($meta['id'], $imagesDir));
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
    exit(1);
}
