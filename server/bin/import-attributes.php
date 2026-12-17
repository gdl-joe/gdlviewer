<?php

declare(strict_types=1);

/**
 * Convert an Archicad attribute export (XML) into storage/attributes/<name>.json.
 *
 * Usage: php bin/import-attributes.php <export.xml> <name> "<pen table>"
 * Example: php bin/import-attributes.php "../Attribute Export/Ohne Titel.xml" ac27-standard "04 S/W 1:20/50"
 */

use GdlWeb\Attributes\AttributeImporter;

require __DIR__ . '/../vendor/autoload.php';

if ($argc < 4) {
    fwrite(STDERR, "Aufruf: php bin/import-attributes.php <export.xml> <name> \"<Stiftsatz>\"\n");
    exit(1);
}
[, $xmlFile, $name, $penTable] = $argv;
if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) !== 1) {
    fwrite(STDERR, "Ungültiger Name: $name\n");
    exit(1);
}

try {
    $table = AttributeImporter::fromXml((string) file_get_contents($xmlFile), $penTable);
} catch (Throwable $e) {
    fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
    exit(1);
}

$out = dirname(__DIR__) . "/storage/attributes/$name.json";
// keep texture images assigned earlier by bin/import-textures.php (same surface, same texture name)
if (is_file($out)) {
    $old = json_decode((string) file_get_contents($out), true);
    foreach ($table['materials'] as $idx => &$m) {
        $prev = $old['materials'][$idx]['texture'] ?? null;
        if (isset($prev['file'], $m['texture']['name']) && $prev['name'] === $m['texture']['name']) {
            $m['texture']['file'] = $prev['file'];
        }
    }
    unset($m);
}
file_put_contents($out, json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
printf(
    "%s: %d Oberflächen, %d Baustoffe, %d Stiftsätze (aktiv: %s), %d Schraffuren, %d Linientypen, %d Profile — %d KB\n",
    $name,
    count($table['materials']),
    count($table['buildingMaterials']),
    count($table['penTables']),
    $table['activePenTable'],
    count($table['fills']),
    count($table['lineTypes']),
    count($table['profiles']),
    (int) (filesize($out) / 1024),
);
